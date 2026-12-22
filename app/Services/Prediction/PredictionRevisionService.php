<?php

namespace App\Services\Prediction;

use App\Models\Prediction;

/**
 * La revue locale examine le pronostic Python. Elle peut le valider ou
 * proposer une alternative distincte. Elle ne remplace jamais le pronostic
 * initial et ne fabrique pas de probabilité.
 */
class PredictionRevisionService
{
    public const POLICY_VERSION = 'hybrid_revision_v4';

    public const STATUS_VALIDATED = 'VALIDATED';

    /**
     * Statut historique produit par la revue locale. Il reste reconnu pour
     * les pronostics déjà enregistrés et se comporte comme une validation.
     */
    public const STATUS_VALIDATED_LOCAL = 'VALIDATED_LOCAL_RULES';

    public const STATUS_WITH_ALTERNATIVE = 'NOT_VALIDATED_WITH_ALTERNATIVE';

    public const STATUS_WITHOUT_ALTERNATIVE = 'NOT_VALIDATED_WITHOUT_ALTERNATIVE';

    public const STATUS_INSUFFICIENT = 'INSUFFICIENT_INFORMATION';

    public const STATUS_FAILED = 'REVIEW_FAILED';

    /** Statuts qui ne doivent jamais être présentés comme une validation. */
    public const UNVALIDATED_STATUSES = [
        self::STATUS_WITH_ALTERNATIVE,
        self::STATUS_WITHOUT_ALTERNATIVE,
        self::STATUS_INSUFFICIENT,
        self::STATUS_FAILED,
    ];

    public function review(array $result, array $context): array
    {
        $oddsContext = $context['odds_context'] ?? [];
        $candidates = $this->candidatesFromResult($result, $oddsContext);
        $initial = $this->initialCandidate($candidates, $context);
        $quality = (float) ($context['quality_score'] ?? 0);

        if (! $initial || count($candidates) === 0) {
            return $this->assemble(
                self::STATUS_INSUFFICIENT,
                $initial,
                null,
                'Aucun marché calculable n’est disponible : la revue n’a pas pu être effectuée.',
                ['no_calculable_market'],
                $candidates,
                'low',
                'local_revision_rules',
                self::POLICY_VERSION,
                null
            );
        }

        $aiReview = $this->localReview(array_merge($context, [
            'initial_candidate' => $initial,
            'candidates' => $candidates,
            'python_result' => [
                'expected_goals' => $result['expected_goals'] ?? [],
                'probabilities' => $result['probabilities'] ?? [],
                'warnings' => $result['warnings'] ?? [],
                'quality' => $result['quality'] ?? [],
            ],
        ]));

        // Une décision inexploitable reste un échec : l'absence d'évaluation
        // n'est jamais présentée comme une validation.
        $canonical = is_array($aiReview) ? $this->canonicalDecision($aiReview) : 'failed';

        if (! is_array($aiReview) || $canonical === 'failed') {
            return $this->assemble(
                self::STATUS_FAILED,
                $initial,
                null,
                'La revue n’a pas pu être effectuée. L’absence de réponse n’est pas une validation.',
                array_values(array_unique(array_merge(
                    (array) ($aiReview['risk_factors'] ?? []),
                    ['ai_review_unavailable'],
                    $this->qualityRisks($quality)
                ))),
                $candidates,
                'low',
                $aiReview['provider'] ?? 'local_review_rules',
                $aiReview['model'] ?? self::POLICY_VERSION,
                is_array($aiReview) ? $aiReview : null
            );
        }

        $risks = array_values(array_filter((array) ($aiReview['risk_factors'] ?? []), 'is_string'));
        $reasoning = is_string($aiReview['reasoning'] ?? null) && $aiReview['reasoning'] !== ''
            ? $aiReview['reasoning']
            : 'La revue n’a pas fourni d’explication.';

        if ($canonical === 'validated') {
            $review = $this->assemble(
                self::STATUS_VALIDATED,
                $initial,
                null,
                $reasoning,
                array_values(array_unique(array_merge($risks, $this->qualityRisks($quality)))),
                $candidates,
                (string) ($aiReview['confidence_in_revision'] ?? 'low'),
                (string) ($aiReview['provider'] ?? 'local_review_rules'),
                $aiReview['model'] ?? null,
                $aiReview,
                $aiReview['supporting_factors'] ?? []
            );

            // Un pronostic validé publie la sélection principale classée par
            // le moteur Python (par exemple le pick « prudent » corners), et
            // non l'alternative proposée par la revue.
            if (($primary = $this->primaryClassifiedCandidate($result, $context)) !== null) {
                $review['published_candidate'] = $primary;
            }

            return $review;
        }

        if ($canonical === 'insufficient') {
            return $this->assemble(
                self::STATUS_INSUFFICIENT,
                $initial,
                null,
                $reasoning.' Informations insuffisantes pour confirmer la sélection.',
                array_values(array_unique(array_merge($risks, ['insufficient_information'], $this->qualityRisks($quality)))),
                $candidates,
                (string) ($aiReview['confidence_in_revision'] ?? 'low'),
                (string) ($aiReview['provider'] ?? 'local_review_rules'),
                $aiReview['model'] ?? null,
                $aiReview,
                $aiReview['supporting_factors'] ?? []
            );
        }

        $alternative = null;
        if ($canonical === 'not_validated') {
            $alternative = $this->resolveAlternative($this->proposalFromReview($aiReview), $candidates, $initial);
            if ($alternative === null && $this->proposalFromReview($aiReview) !== null) {
                $risks[] = 'invalid_ai_candidate_rejected';
            }
        }

        return $this->assemble(
            $alternative ? self::STATUS_WITH_ALTERNATIVE : self::STATUS_WITHOUT_ALTERNATIVE,
            $initial,
            $alternative,
            $reasoning,
            array_values(array_unique(array_merge($risks, $this->qualityRisks($quality)))),
            $candidates,
            (string) ($aiReview['confidence_in_revision'] ?? 'low'),
            (string) ($aiReview['provider'] ?? 'local_review_rules'),
            $aiReview['model'] ?? null,
            $aiReview,
            $aiReview['supporting_factors'] ?? []
        );
    }

    /**
     * Revue locale : contrôle de la valeur et du risque du pronostic, puis
     * sélection d'une alternative parmi les marchés déjà calculés.
     */
    public function localReview(array $context): array
    {
        $initial = $context['initial_candidate'] ?? null;
        $candidates = $context['candidates'] ?? [];

        if (! is_array($initial) || empty($candidates)) {
            return [
                'decision' => 'insufficient_information',
                'candidate_key' => null,
                'alternative_market' => null,
                'alternative_selection' => null,
                'alternative_reason' => null,
                'reasoning' => 'Informations statistiques insuffisantes pour évaluer la rencontre.',
                'supporting_factors' => [],
                'risk_factors' => ['insufficient_data'],
                'confidence_in_revision' => 'low',
                'provider' => 'local_review_rules',
                'model' => 'local_rules_engine',
            ];
        }

        $odds = (float) ($initial['odds'] ?? 0);
        $prob = (float) ($initial['probability'] ?? 0);
        $market = (string) ($initial['market'] ?? '');
        $label = (string) ($initial['label'] ?? '');

        // Analyse critique de rentabilité et de risque :
        // 1. Cote trop faible (< 1.28) -> ne vaut pas le coup d'être pariée
        // 2. Victoire sèche 1N2 avec probabilité incertaine (< 0.58) -> trop risquée
        $needsAlternative = ($odds > 0 && $odds < 1.28) || ($market === '1N2' && $prob < 0.58);

        if ($needsAlternative) {
            // Recherche de la meilleure alternative parmi les marchés supportés
            $bestAlt = null;
            $bestScore = -999.0;
            foreach ($candidates as $c) {
                if (($c['candidate_key'] ?? '') === ($initial['candidate_key'] ?? '')) {
                    continue;
                }
                $cOdds = (float) ($c['odds'] ?? 1.40);
                $cProb = (float) ($c['probability'] ?? 0);
                $cMarket = (string) ($c['market'] ?? '');

                // Exclure les cotes dérisoires et les issues trop hasardeuses
                if ($cProb < 0.52 || $cOdds < 1.28 || $cOdds > 2.30) {
                    continue;
                }
                // Favoriser les marchés fiables : Double chance, BTTS, Total buts
                $weight = match ($cMarket) {
                    'double_chance' => 1.25,
                    'btts' => 1.20,
                    'totals', 'total_goals' => 1.15,
                    default => 0.95,
                };
                // Les cartons et les corners restent des alternatives de dernier
                // recours, jamais le premier choix quand un autre marché existe.
                if (MarketNormalizationService::isLowPriorityMarket($cMarket, $c['family'] ?? null)) {
                    $weight *= 0.60;
                }
                $score = ($cProb * 0.55 + ($cOdds / 2.5) * 0.25) * $weight;
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestAlt = $c;
                }
            }

            if ($bestAlt) {
                $altLabel = $bestAlt['label'] ?? 'Alternative';
                $altOdds = number_format((float) ($bestAlt['odds'] ?? 1.40), 2);
                $altProb = round(((float) ($bestAlt['probability'] ?? 0)) * 100);

                $altReason = ($odds > 0 && $odds < 1.28)
                    ? "La sélection initiale '{$label}' présente une cote trop faible (@" . number_format($odds, 2) . ") ne justifiant pas la prise de risque. L'alternative '{$altLabel}' offre une cote plus abordable (@{$altOdds}) avec une excellente fiabilité ({$altProb}%)."
                    : "La victoire sèche comporte un risque élevé sur cette rencontre équilibrée. L'alternative '{$altLabel}' sécurise le scénario avec une probabilité robuste ({$altProb}%) à cote @{$altOdds}.";

                return [
                    'decision' => 'not_validated',
                    'candidate_key' => $bestAlt['candidate_key'],
                    'alternative_market' => $bestAlt['market'],
                    'alternative_selection' => $bestAlt['selection'],
                    'alternative_reason' => $altReason,
                    'reasoning' => "Pronostic initial contesté en raison d'un rapport risque/gain défavorable. Proposition d'un marché alternatif plus rémunérateur et sécurisé.",
                    'supporting_factors' => ["Probabilité solide de l'alternative ({$altProb}%)", "Cote rémunératrice (@{$altOdds})"],
                    'risk_factors' => ['initial_selection_unfavorable_value'],
                    'confidence_in_revision' => 'medium',
                    'provider' => 'local_review_rules',
                    'model' => 'local_rules_engine',
                ];
            }
        }

        $pct = round($prob * 100);
        $oddsStr = $odds > 0 ? " à cote @" . number_format($odds, 2) : "";

        return [
            'decision' => 'validated',
            'candidate_key' => null,
            'alternative_market' => null,
            'alternative_selection' => null,
            'alternative_reason' => null,
            'reasoning' => "Le pronostic '{$label}' est validé : les distributions statistiques soutiennent cette sélection ({$pct}% de probabilité{$oddsStr}) avec un équilibre risque/gain satisfaisant.",
            'supporting_factors' => ["Probabilité robuste de {$pct}%", 'Rentabilité confirmée'],
            'risk_factors' => [],
            'confidence_in_revision' => 'high',
            'provider' => 'local_review_rules',
            'model' => 'local_rules_engine',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return match (strtoupper((string) $status)) {
            self::STATUS_VALIDATED, 'VALIDATED' => 'Validé par le moteur local',
            self::STATUS_VALIDATED_LOCAL, 'VALIDATED_LOCAL_RULES' => 'Validé par le moteur local',
            self::STATUS_WITH_ALTERNATIVE, 'NOT_VALIDATED_WITH_ALTERNATIVE' => 'Non validé (alternative proposée)',
            self::STATUS_WITHOUT_ALTERNATIVE, 'NOT_VALIDATED_WITHOUT_ALTERNATIVE', 'NOT_VALIDATED' => 'Non validé',
            self::STATUS_INSUFFICIENT, 'INSUFFICIENT_INFORMATION', 'INSUFFICIENT_DATA' => 'Non évalué (informations insuffisantes)',
            self::STATUS_FAILED, 'FAILED', 'REVIEW_FAILED' => 'Non évalué (revue indisponible)',
            default => 'Non évalué',
        };
    }

    /**
     * Les anciens pronostics sans statut de revue restent éligibles.
     * Un refus, un manque d'information ou un échec technique ne l'est pas.
     */
    public function pythonPickEligibleForParlay(Prediction $prediction): bool
    {
        $status = (string) ($prediction->review_decision ?? '');

        return ! in_array($status, self::UNVALIDATED_STATUSES, true);
    }

    /**
     * L'alternative n'entre dans un combiné qu'après les contrôles techniques
     * et seulement si la configuration l'autorise. Le pronostic Python validé
     * reste le seul choix lorsqu'il est éligible.
     */
    public function alternativeForParlay(Prediction $prediction): ?array
    {
        if ($prediction->review_decision !== self::STATUS_WITH_ALTERNATIVE) {
            return null;
        }
        if ($this->pythonPickEligibleForParlay($prediction)) {
            return null;
        }

        $alternative = data_get($prediction->market_metrics_json, 'review.alternative');
        if (! is_array($alternative)) {
            return null;
        }

        $origin = (string) ($alternative['origin'] ?? '');
        if ($origin === 'PYTHON' && ($alternative['technically_valid'] ?? false) && is_numeric($alternative['probability'] ?? null)) {
            return $alternative;
        }

        $allowAi = (bool) config('services.hybrid_prediction.allow_ai_in_parlays', true);
        if ($origin === 'AI_ESTIMATE' && $allowAi && is_numeric($alternative['ai_probability'] ?? null) && ($alternative['market_recognized'] ?? false)) {
            return $alternative;
        }

        return null;
    }

    public static function presentsAsValidated(?string $reviewDecision): bool
    {
        return ! in_array((string) $reviewDecision, self::UNVALIDATED_STATUSES, true);
    }

    public function storedReview(array $review): array
    {
        return [
            'status' => $review['review_status'] ?? self::STATUS_FAILED,
            'status_label' => self::statusLabel($review['review_status'] ?? null),
            'explanation' => (string) ($review['reasoning'] ?? ''),
            'python' => $this->displayPython($review['python_candidate'] ?? null),
            'alternative' => $this->displayAlternative($review['alternative'] ?? null),
            'published_selection' => $this->displayPython($this->publishedCandidate($review)),
        ];
    }

    /**
     * Sélection réellement publiée : la principale du moteur Python, jamais
     * l'alternative proposée par la revue. Une validation ne remplace donc pas
     * le pronostic par son alternative : celle-ci reste une proposition
     * consultable, publiée seulement si elle devient elle-même le candidat
     * principal d'une nouvelle génération.
     */
    public function publishedCandidate(array $review): ?array
    {
        $candidate = null;
        if (is_array($review['published_candidate'] ?? null)) {
            $candidate = $review['published_candidate'];
        } else {
            $python = $review['python_candidate'] ?? $review['initial_candidate'] ?? null;
            $candidate = is_array($python)
                ? $python
                : (is_array($review['published_selection'] ?? null) ? $review['published_selection'] : null);
        }

        // Tirs et fautes ne sont plus publiés, même si une ancienne revue les
        // avait retenus.
        if (is_array($candidate)
            && MarketNormalizationService::isRetiredMarket($candidate['market'] ?? null, $candidate['family'] ?? null)) {
            return null;
        }

        return $candidate;
    }

    public static function presentationFromPrediction(?Prediction $prediction): ?array
    {
        if (! $prediction) {
            return null;
        }

        $stored = data_get($prediction->market_metrics_json, 'review');
        if (! is_array($stored) || ! isset($stored['status'])) {
            return null;
        }

        // Le libellé est toujours dérivé du statut, jamais lu tel quel : les
        // revues enregistrées conservent leur statut mais adoptent le
        // vocabulaire courant (validé / non validé / non évalué).
        $stored['status_label'] = self::statusLabel($stored['status']);

        return $stored;
    }

    public function candidatesFromResult(array $result, array $oddsContext = []): array
    {
        $markets = $result['markets'] ?? [];
        $seenKeys = [];
        $candidates = [];
        // Mesure réelle par marché. La probabilité est corrigée pour suivre le
        // taux observé ; aucun marché n'est retiré.
        $marketCalibration = app(MarketCalibrationService::class);
        $add = function (
            string $market,
            string $selection,
            string $label,
            $probability,
            ?float $line = null,
            ?float $odds = null,
            ?string $family = null,
            ?float $reliability = null,
            ?string $coverage = 'full',
            ?string $marketStatus = 'supported'
        ) use (&$candidates, &$seenKeys, $marketCalibration): void {
            if (! is_numeric($probability)) return;
            $probability = (float) $probability;
            if ($probability <= 0 || $probability >= 1) return;

            // Exclusion stricte des marchés avec couverture absente ou statut insuffisant/non supporté
            if ($coverage === 'none' || in_array($marketStatus, ['insufficient', 'unsupported'], true)) {
                return;
            }

            // Les marchés de tirs et de fautes sont retirés du catalogue :
            // aucun candidat ne doit plus être produit ni publié.
            if (MarketNormalizationService::isRetiredMarket($market, $family)) {
                return;
            }

            $key = $market.':'.$selection.($line !== null ? ':'.$line : '');
            // La probabilité du modèle sert au contrôle de désaccord avec la
            // cote ; la probabilité publiée suit la mesure réelle du marché.
            $modelProbability = $probability;
            $probability = $marketCalibration->adaptProbability($market, $probability);

            // Cote réelle si fournie, sinon estimation explicite (marquée
            // comme telle : elle ne sera jamais affichée comme un prix bookmaker).
            $isBookmakerOdds = $odds !== null && $odds > 1.01;
            if (! $isBookmakerOdds) {
                // Marge bookmaker de ~6% : cote décimale = (1 / prob) * 0.94
                $odds = round(max(1.02, (1.0 / $probability) * 0.94), 2);
            } else {
                $odds = round($odds, 2);
                // Désaccord trop fort entre le modèle et le marché : candidat
                // écarté plutôt que publié comme une certitude.
                if (abs($modelProbability - (1.0 / $odds)) > 0.22) {
                    return;
                }
            }

            if (isset($seenKeys[$key])) {
                // Un identifiant de marché dupliqué ne doit pas priver le
                // candidat de sa cote bookmaker : la cote réelle remplace
                // toujours l'estimation équivalente.
                $existingIndex = $seenKeys[$key];
                if (($candidates[$existingIndex]['odds_source'] ?? '') === 'bookmaker' || ! $isBookmakerOdds) {
                    return;
                }
                $candidates[$existingIndex]['odds'] = $odds;
                $candidates[$existingIndex]['odds_source'] = 'bookmaker';
                $candidates[$existingIndex]['expected_value'] = round(($probability * $odds) - 1.0, 4);

                return;
            }
            $seenKeys[$key] = count($candidates);

            $candidates[] = [
                'candidate_key' => $key,
                'market' => $market,
                'selection' => $selection,
                'label' => $label,
                'line' => $line,
                'probability' => round($probability, 4),
                'odds' => $odds,
                'odds_source' => $isBookmakerOdds ? 'bookmaker' : 'estimated',
                'expected_value' => $isBookmakerOdds ? round(($probability * $odds) - 1.0, 4) : null,
                'family' => $family ?: $this->marketFamily($market, $selection),
                'reliability' => $reliability !== null ? round((float) $reliability, 4) : 0.65,
                'coverage' => $coverage ?: 'full',
                'market_status' => $marketStatus ?: 'supported',
                'calibration_status' => 'insufficient_sample',
                'high_confidence' => false,
            ];
        };

        // 0. Marchés étendus issus du moteur Python (MarketEngine : 86 marchés)
        if (! empty($result['market_predictions']) && is_array($result['market_predictions'])) {
            foreach ($result['market_predictions'] as $pred) {
                if (! is_array($pred) || empty($pred['market_id']) || empty($pred['selection'])) {
                    continue;
                }
                // Le moteur Python emploie parfois un alias (`1x2`)
                // pour le même marché que les blocs canoniques ci-dessous : sans
                // normalisation, le candidat sans cote bookmaker gagnait la
                // déduplication et l'alternative devenait inutilisable.
                $mId = $this->canonicalMarketId((string) $pred['market_id']);
                $sel = (string) $pred['selection'];
                $prob = $pred['probability'] ?? null;
                $line = isset($pred['line']) && is_numeric($pred['line']) ? (float) $pred['line'] : null;
                $pLabel = (string) ($pred['selection_label'] ?? $pred['market_name'] ?? $sel);
                $rel = isset($pred['reliability']) ? (float) $pred['reliability'] : null;
                $cov = isset($pred['coverage']) ? (string) $pred['coverage'] : 'partial';
                $fam = isset($pred['family']) ? (string) $pred['family'] : null;
                $mStatus = isset($pred['market_status']) ? (string) $pred['market_status'] : 'supported';

                // Cote bookmaker réelle quand le marché importé en fournit une
                // (buts par équipe, total et résultat de la 1re mi-temps).
                // Sans cote, le prix reste explicitement estimé.
                $bookOdds = $this->marketOdds($mId, $sel, $line, $oddsContext);

                $add($mId, $sel, $pLabel, $prob, $line, $bookOdds, $fam, $rel, $cov, $mStatus);
            }
        }

        // 1N2
        foreach (['home' => 'Victoire domicile', 'draw' => 'Match nul', 'away' => 'Victoire extérieur'] as $key => $label) {
            $prob = $markets['1N2'][$key] ?? null;
            $odd = $oddsContext['1N2'][$key] ?? null;
            $add('1N2', $key, $label, $prob, null, $odd);
        }

        // Double Chance
        $oneN2Odds = $oddsContext['1N2'] ?? [];
        $o1 = (float) ($oneN2Odds['home'] ?? 0);
        $oX = (float) ($oneN2Odds['draw'] ?? 0);
        $o2 = (float) ($oneN2Odds['away'] ?? 0);

        foreach (($markets['double_chance'] ?? []) as $key => $probability) {
            // Prix réel du bookmaker quand il existe, sinon prix dérivé du 1N2.
            $odd = $oddsContext['double_chance'][(string) $key] ?? null;
            if ($odd === null && $key === '1X' && $o1 > 1 && $oX > 1) {
                $odd = 1.0 / ((1.0 / $o1) + (1.0 / $oX));
            } elseif ($odd === null && $key === 'X2' && $oX > 1 && $o2 > 1) {
                $odd = 1.0 / ((1.0 / $oX) + (1.0 / $o2));
            } elseif ($odd === null && $key === '12' && $o1 > 1 && $o2 > 1) {
                $odd = 1.0 / ((1.0 / $o1) + (1.0 / $o2));
            }
            $label = match ((string) $key) {
                '1X' => 'Double chance 1X (Domicile ou Nul)',
                'X2' => 'Double chance X2 (Nul ou Extérieur)',
                '12' => 'Double chance 12 (Pas de nul)',
                default => (string) $key,
            };
            $add('double_chance', (string) $key, $label, $probability, null, $odd);
        }

        // Totaux de buts. Les lignes 0,5 à 4,5 viennent de la même matrice.
        // Une ligne n'est publiée que si sa probabilité existe : rien n'est inventé.
        foreach (($markets['totals'] ?? []) as $key => $probability) {
            if (preg_match('/^(over|under)_(\d+)_(\d+)$/', (string) $key, $parts)) {
                $type = $parts[1];
                $line = (float) ($parts[2].'.'.$parts[3]);
                if (! in_array($line, [0.5, 1.5, 2.5, 3.5, 4.5], true)) {
                    continue;
                }
                $odd = $oddsContext['totals'][(string) $line][$type] ?? null;
                $label = ($type === 'over' ? 'Plus de ' : 'Moins de ').$parts[2].','.$parts[3].' buts';
                $add('totals', (string) $key, $label, $probability, $line, $odd);
            }
        }

        $homeName = (string) ($oddsContext['home_team'] ?? 'Domicile');
        $awayName = (string) ($oddsContext['away_team'] ?? 'Extérieur');

        foreach (['home' => $homeName, 'away' => $awayName] as $side => $team) {
            foreach (['over', 'under'] as $direction) {
                foreach ([0.5, 1.5, 2.5] as $line) {
                    $teamKey = str_replace('.', '_', (string) $line);
                    $prob = $markets['team_totals'][$side][$direction.'_'.$teamKey] ?? null;
                    $oddsKey = $side.'_'.$direction.'@'.$line;
                    $legacyKey = $side.'.'.$direction.'@'.$line;
                    $odd = $oddsContext['team_totals'][$oddsKey] ?? $oddsContext['team_totals'][$legacyKey] ?? null;
                    $label = ($direction === 'over' ? 'Plus de ' : 'Moins de ').str_replace('.', ',', (string) $line).' buts — '.$team;
                    $add('team_totals', $side.'_'.strtoupper($direction).'_'.$line, $label, $prob, $line, $odd !== null ? (float) $odd : null);
                }
            }
        }

        foreach (($markets['asian_totals'] ?? []) as $lineKey => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $line = (float) ($entry['line'] ?? $lineKey);
            foreach (['over' => 'Plus de ', 'under' => 'Moins de '] as $direction => $prefix) {
                $win = $entry[$direction]['win'] ?? null;
                $push = $entry[$direction]['push'] ?? null;
                if (! is_numeric($win) || ! is_numeric($push)) {
                    continue;
                }
                $selection = $direction.'_'.str_replace('.', '_', number_format($line, 1, '.', ''));
                $label = $prefix.str_replace('.', ',', number_format($line, 1, '.', '')).' buts (remboursement si total exact)';
                $odd = $oddsContext['asian_totals'][(string) $line][$direction] ?? null;
                $before = count($candidates);
                $add('asian_totals', $selection, $label, $win, $line, $odd !== null ? (float) $odd : null);
                if (count($candidates) > $before) {
                    $candidates[array_key_last($candidates)]['push_probability'] = round((float) $push, 4);
                }
            }
        }

        foreach (['home' => $homeName, 'away' => $awayName] as $side => $team) {
            foreach (($markets['asian_team_totals'][$side] ?? []) as $lineKey => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $line = (float) ($entry['line'] ?? $lineKey);
                foreach (['over' => 'Plus de ', 'under' => 'Moins de '] as $direction => $prefix) {
                    $win = $entry[$direction]['win'] ?? null;
                    $push = $entry[$direction]['push'] ?? null;
                    if (! is_numeric($win) || ! is_numeric($push)) {
                        continue;
                    }
                    $selection = $side.'_'.strtoupper($direction).'_'.number_format($line, 1, '.', '');
                    $label = $team.' : '.$prefix.str_replace('.', ',', number_format($line, 1, '.', '')).' but (remboursement si total exact)';
                    $before = count($candidates);
                    $add('asian_team_totals', $selection, $label, $win, $line, null);
                    if (count($candidates) > $before) {
                        $candidates[array_key_last($candidates)]['push_probability'] = round((float) $push, 4);
                    }
                }
            }
        }

        // BTTS : seule la sélection positive reste publiable. La sélection
        // "Au moins une équipe ne marque pas" est retirée des candidats,
        // alternatives et combinés.
        $prob = $markets['btts']['yes'] ?? null;
        $odd = $oddsContext['btts']['yes'] ?? null;
        $add('btts', 'yes', 'Les deux équipes marquent', $prob, null, $odd);

        // Handicap asiatique : uniquement les lignes pour lesquelles une cote
        // bookmaker réelle existe (aucune cote estimée sur ce marché).
        foreach (($oddsContext['handicap'] ?? []) as $handicap) {
            $side = $handicap['selection'] ?? null;
            if (! in_array($side, ['HOME', 'AWAY'], true) || ! isset($handicap['line'])) {
                continue;
            }
            $rawLine = (float) $handicap['line'];
            $homeLine = $side === 'HOME' ? $rawLine : -$rawLine;
            $entry = $markets['asian_handicap'][$this->handicapKey($homeLine)] ?? null;
            if (! $entry) {
                continue;
            }
            $sideKey = $side === 'HOME' ? 'home' : 'away';
            $prob = (float) ($entry[$sideKey]['win'] ?? 0) + 0.5 * (float) ($entry[$sideKey]['half_win'] ?? 0);
            $team = $side === 'HOME' ? $homeName : $awayName;
            $lineLabel = ($rawLine > 0 ? '+' : '') . rtrim(rtrim(number_format($rawLine, 2, ',', ''), '0'), ',');
            $add('asian_handicap', 'AH_' . $side . '_' . $rawLine, "{$team} handicap {$lineLabel}", $prob, $rawLine, (float) $handicap['odds']);
        }

        return $candidates;
    }

    /**
     * Conserve le barème de diversité des marchés. Il ne remplace pas le
     * pronostic Python : une alternative vient de la revue locale, puis
     * passe par les contrôles de marché.
     */
    private function marketDiversityBonus(string $market): float
    {
        return match ($market) {
            default => 0.0,
        };
    }

    /**
     * Choisit un marché tournant fiable, à cote bookmaker réelle, proche de
     * la sélection initiale. Retourne null si aucun marché ne convient.
     */
    private function rotationOverride(array $initial, array $candidates, array $context): ?array
    {
        $preferredMarket = $this->rotatedMarket((string) ($context['match_id'] ?? ''));
        if ($preferredMarket === '1N2' || $preferredMarket === ($initial['market'] ?? '')) {
            return null;
        }

        $initialProb = (float) ($initial['probability'] ?? 0.50);

        return collect($candidates)
            ->reject(fn (array $candidate): bool => ($candidate['candidate_key'] ?? '') === ($initial['candidate_key'] ?? ''))
            ->first(fn (array $candidate): bool => ($candidate['market'] ?? '') === $preferredMarket
                && ($candidate['odds_source'] ?? '') === 'bookmaker'
                && (float) ($candidate['probability'] ?? 0) >= max(0.52, $initialProb - 0.10));
    }

    /**
     * Convertit une ligne de handicap côté domicile en clé du modèle.
     */
    private function handicapKey(float $line): string
    {
        $body = str_replace('.', '_', (string) abs($line));
        if (! str_contains($body, '_')) {
            $body .= '_0';
        }

        return $line < 0 ? 'm' . $body : $body;
    }

    /**
     * Alternance déterministe des marchés pour éviter qu'un seul type
     * (1N2 ou double chance) écrase l'affichage d'un match à l'autre.
     */
    private function rotatedMarket(string $matchId): string
    {
        $markets = ['btts', 'totals', 'team_totals', 'asian_handicap', '1N2'];
        $seed = crc32($matchId);

        return $markets[$seed % count($markets)];
    }

    /**
     * Alternance des marchés principaux publiés : BTTS, totaux, buts par
     * équipe, double chance et 1N2. Les handicaps restent des alternatives.
     */
    private function primaryRotationMarket(string $matchId): string
    {
        $markets = ['btts', 'totals', 'team_totals', 'double_chance', '1N2'];

        return $markets[crc32($matchId) % count($markets)];
    }

    private function normalizedRotationMarket(string $market): string
    {
        return match (strtolower(trim($market))) {
            'totals', 'total_goals' => 'totals',
            'team_totals', 'team_total_goals' => 'team_totals',
            '1x2', '1n2' => '1N2',
            default => strtolower(trim($market)),
        };
    }

    /**
     * Le pronostic Python est le meilleur candidat calculé, pas forcément le 1N2.
     * Une ligne presque certaine (au-dessus du plafond) ne masque pas un autre
     * marché déjà situé dans la bande de publication. S'il n'y a aucun candidat
     * dans cette bande, la ligne la plus probable reste disponible.
     * Une valeur positive n'est utilisée que lorsqu'une cote bookmaker réelle existe.
     */
    private function initialCandidate(array $candidates, array $context = []): ?array
    {
        if ($candidates === []) {
            return null;
        }

        // Exclusion stricte des marchés sans données, insuffisants, à fiabilité sous 0.35
        // ou des lignes triviales (0.5 / 5.5 / under 4.5) qui n'apportent aucune valeur.
        $isTrivialLine = static function (array $c): bool {
            $m = strtolower(trim((string) ($c['market'] ?? '')));
            $s = strtolower(trim((string) ($c['selection'] ?? '')));
            $line = isset($c['line']) && is_numeric($c['line']) ? (float) $c['line'] : null;

            if (in_array($m, ['totals', 'total_goals'], true)) {
                return in_array($line, [0.5, 5.5], true)
                    || in_array($s, ['over_0_5', 'under_0_5', 'over_5_5', 'under_5_5', 'under_4_5'], true);
            }
            if (in_array($m, ['team_totals', 'team_total_goals'], true)) {
                return in_array($line, [0.5, 5.5], true)
                    || (bool) preg_match('/^(home|away)[_:](over|under)[_:](0[._]5|5[._]5)$/i', $s);
            }

            return false;
        };

        $validCandidates = array_values(array_filter(
            $candidates,
            fn (array $c): bool => ($c['coverage'] ?? 'full') !== 'none'
                && ! in_array($c['market_status'] ?? 'supported', ['insufficient', 'unsupported'], true)
                && (float) ($c['reliability'] ?? 0.50) >= 0.35
                && ! MarketNormalizationService::isRetiredMarket($c['market'] ?? null, $c['family'] ?? null)
                && ! $isTrivialLine($c)
        ));

        if ($validCandidates === []) {
            return null;
        }

        // Dépriorisation stricte des cartons et des corners : ne jamais retenir un
        // marché secondaire comme pronostic officiel principal lorsqu'un marché de
        // football classique existe.
        $preferred = array_values(array_filter(
            $validCandidates,
            fn (array $c): bool => ! MarketNormalizationService::isLowPriorityMarket($c['market'] ?? '', $c['family'] ?? null)
        ));
        $eligibleBase = $preferred !== [] ? $preferred : $validCandidates;

        $floor = (float) config('services.hybrid_prediction.publish_probability_floor', 0.50);
        $ceiling = (float) config('services.hybrid_prediction.publish_probability_ceiling', 0.82);

        // Sélection du pool dans une bande de probabilité, avec repli progressif
        // qui respecte le plafond de publication dès qu'un candidat <= $ceiling existe.
        $withinBand = function (array $candidates) use ($floor, $ceiling): array {
            $inBand = array_values(array_filter(
                $candidates,
                fn (array $c): bool => (float) $c['probability'] >= $floor
                    && (float) $c['probability'] <= $ceiling
            ));
            if ($inBand !== []) {
                return $inBand;
            }

            $belowCeiling = array_values(array_filter(
                $candidates,
                fn (array $c): bool => (float) $c['probability'] <= $ceiling
            ));

            return $belowCeiling !== [] ? $belowCeiling : $candidates;
        };

        // Dépriorisation des marchés de période (totaux et BTTS par mi-temps,
        // résultat/double chance de la mi-temps, HT/FT) et des handicaps : ils
        // restent calculés, catégorisés et consultables, mais ne sont plus la
        // sélection publiée dès qu'un marché de match plus lisible (1N2, double
        // chance, BTTS, total de buts, buts par équipe) est présentable. Leur
        // probabilité et surtout leur fiabilité calibrée (≈ 0,85 contre ≈ 0,71)
        // les faisaient gagner presque toutes les cartes, même à jeu égal.
        //
        // Ils redeviennent la sélection publiée quand la rencontre n'a aucun
        // marché de match complet — les cartes d'une rencontre sans résultat
        // exploitable continuent donc d'afficher un marché de période ou un
        // handicap.
        $classicCandidates = array_values(array_filter(
            $eligibleBase,
            fn (array $c): bool => ! MarketNormalizationService::isSecondaryMarket($c['market'] ?? null, $c['family'] ?? null)
        ));
        $pool = $classicCandidates !== []
            ? $withinBand($classicCandidates)
            : $withinBand($eligibleBase);

        // Alternance déterministe des marchés principaux : sans elle, la
        // double chance (très probable) écrasait systématiquement le BTTS, les
        // totaux et le 1N2. Le marché tournant n'est retenu que s'il est
        // réellement présentable dans la bande de publication.
        $matchId = (string) ($context['match_id'] ?? '');
        if ($matchId !== '') {
            $preferredMarket = $this->primaryRotationMarket($matchId);
            foreach ($pool as $candidate) {
                if ($this->normalizedRotationMarket((string) ($candidate['market'] ?? '')) === $preferredMarket) {
                    return $this->withReliability($candidate);
                }
            }
        }

        // Score multi-critères statistique équitable :
        // 1. Probabilité calibrée (45%)
        // 2. Fiabilité de la famille (35%)
        // 3. Couverture des données (15%)
        // 4. Bonus d'espérance mathématique si cote bookmaker réelle disponible (+EV)
        $scoreFn = function (array $c): float {
            $prob = (float) $c['probability'];
            $rel = (float) ($c['reliability'] ?? 0.65);
            $cov = match ($c['coverage'] ?? 'full') {
                'full' => 1.0,
                'partial' => 0.75,
                'thin' => 0.40,
                default => 0.70,
            };

            $evBonus = 0.0;
            if (($c['odds_source'] ?? '') === 'bookmaker' && is_numeric($c['expected_value'] ?? null)) {
                $ev = (float) $c['expected_value'];
                if ($ev > 0) {
                    $evBonus = min(0.10, $ev * 0.35);
                }
            }

            // Pénalisation des marchés secondaires (cartons, corners) au cas où
            // aucun autre marché n'est disponible.
            $lowPriorityPenalty = MarketNormalizationService::isLowPriorityMarket($c['market'] ?? '', $c['family'] ?? null) ? -0.30 : 0.0;

            // Les lignes "Plus de 1,5 but" sont mécaniquement très probables
            // (souvent > 75 %) et écrasaient 1N2, double chance et BTTS dans
            // presque toutes les cartes. Elles restent publiables, mais plus
            // seulement comme choix de repli.
            $lowLinePenalty = 0.0;
            $m = strtolower((string) ($c['market'] ?? ''));
            if (in_array($m, ['totals', 'total_goals'], true)) {
                $line = isset($c['line']) && is_numeric($c['line']) ? (float) $c['line'] : null;
                if ($line !== null && $line <= 1.5) {
                    $lowLinePenalty = -0.14;
                }
            }

            // Pénalisation des lignes défensives à haute probabilité sans cote
            // bookmaker réelle (ex: équipe -2,5 buts, match -3,5 buts) pour éviter
            // qu'elles n'écrasent 1N2, Double chance, BTTS et Total buts 1,5/2,5.
            $defensiveBiasPenalty = 0.0;
            if (($c['odds_source'] ?? '') !== 'bookmaker') {
                $m = strtolower((string) ($c['market'] ?? ''));
                $s = strtolower((string) ($c['selection'] ?? ''));
                $line = isset($c['line']) && is_numeric($c['line']) ? (float) $c['line'] : null;
                if (in_array($m, ['team_totals', 'team_total_goals'], true)) {
                    $isHighUnder = str_contains($s, 'under_2_5') || str_contains($s, 'under_2.5')
                        || ($line !== null && $line >= 2.5 && str_contains($s, 'under'));
                    if ($isHighUnder) {
                        $defensiveBiasPenalty = -0.11;
                    }
                } elseif (in_array($m, ['totals', 'total_goals'], true)) {
                    $isHighUnder = str_contains($s, 'under_3_5') || str_contains($s, 'under_4_5')
                        || ($line !== null && $line >= 3.5 && str_contains($s, 'under'));
                    if ($isHighUnder) {
                        $defensiveBiasPenalty = -0.08;
                    }
                }
            }

            return (0.45 * $prob) + (0.35 * $rel) + (0.15 * $cov) + $evBonus + $lowPriorityPenalty + $defensiveBiasPenalty + $lowLinePenalty;
        };

        usort($pool, fn (array $a, array $b): int => $scoreFn($b) <=> $scoreFn($a));

        return $this->withReliability($pool[0]);
    }

    /**
     * Aucune famille n'est fiable par son seul libellé.
     * Sans échantillon historique suffisant, la confiance élevée reste refusée.
     */
    private function withReliability(array $candidate): array
    {
        $family = $this->marketFamily((string) $candidate['market'], (string) $candidate['selection']);
        $calibrated = $this->familyCalibrated($family);
        $candidate['market_family'] = $family;
        $candidate['calibration_status'] = $calibrated ? 'calibrated' : 'insufficient_sample';
        $candidate['high_confidence'] = $calibrated && (float) $candidate['probability'] >= 0.60;
        $candidate['calibration_label'] = $calibrated
            ? 'Calibration historique disponible'
            : 'Non suffisamment calibré';

        return $candidate;
    }

    public function marketFamily(string $market, string $selection): string
    {
        return match ($market) {
            '1N2' => '1X2',
            'double_chance' => $selection === '12' ? '12' : '1X2',
            'btts' => $selection === 'yes' ? 'BTTS Oui' : null,
            'totals' => 'Over/Under',
            'team_totals', 'asian_team_totals' => 'Buts équipe',
            'asian_totals', 'asian_handicap' => 'Ligne asiatique',
            default => $market,
        };
    }

    public function familyCalibrated(string $family): bool
    {
        if ($family === '' || ! \Illuminate\Support\Facades\Schema::hasTable('prediction_evaluations')) {
            return false;
        }

        $minimum = max(1, (int) config('services.hybrid_prediction.min_calibration_sample', 30));

        return \App\Models\PredictionEvaluation::query()
            ->where('market_group', $family)
            ->whereIn('status', ['WON', 'LOST'])
            ->count() >= $minimum;
    }

    private function assemble(
        string $status,
        ?array $python,
        ?array $alternative,
        string $reasoning,
        array $risks,
        array $candidates,
        string $confidence,
        string $provider,
        ?string $model,
        ?array $aiResponse,
        array $supporting = [],
        array $missing = []
    ): array {
        $python = $python ? $this->withPythonOrigin($python) : null;

        return [
            'decision' => $status,
            'review_status' => $status,
            'initial_candidate' => $python,
            'python_candidate' => $python,
            'alternative' => $alternative,
            'final_candidate' => $python,
            'published_selection' => $python,
            'prediction_origin' => 'PYTHON_ESTIMATE',
            'source_model' => $model,
            'ai_estimate' => ($alternative['origin'] ?? null) === 'AI_ESTIMATE' ? $alternative : null,
            'reasoning' => $reasoning,
            'supporting_factors' => array_values(array_filter($supporting, 'is_string')),
            'risk_factors' => array_values(array_unique($risks)),
            'missing_data' => array_values(array_filter($missing, 'is_string')),
            'confidence_in_revision' => in_array($confidence, ['low', 'medium', 'high'], true) ? $confidence : 'low',
            'required_recalculation' => ($alternative['origin'] ?? null) === 'PYTHON',
            'parlay_eligible' => in_array($status, [self::STATUS_VALIDATED, self::STATUS_VALIDATED_LOCAL], true) && $python !== null,
            'candidates' => $candidates,
            'provider' => $provider,
            'model' => $model,
            'ai_response' => $aiResponse,
        ];
    }

    private function canonicalDecision(array $review): string
    {
        return match (strtolower((string) ($review['decision'] ?? ''))) {
            'validated', 'keep' => 'validated',
            'not_validated', 'not_validated_with_alternative', 'replace' => 'not_validated',
            'not_validated_without_alternative', 'reject' => 'not_validated_without',
            'insufficient_information', 'insufficient_data' => 'insufficient',
            default => 'failed',
        };
    }

    private function proposalFromReview(array $review): ?array
    {
        if (is_array($review['alternative'] ?? null)) {
            return $review['alternative'];
        }

        $key = $review['candidate_key'] ?? null;
        $market = $review['alternative_market'] ?? $review['market'] ?? null;
        $selection = $review['alternative_selection'] ?? $review['selection'] ?? null;
        if (! $key && ! $market && ! $selection) {
            return null;
        }

        $justification = (string) ($review['alternative_reason']
            ?? $review['justification']
            ?? $review['reasoning']
            ?? '');

        return [
            'candidate_key' => $key,
            'market' => $market,
            'selection' => $selection,
            'line' => $review['line'] ?? null,
            'label' => $review['label'] ?? null,
            'probability' => $review['alternative_probability'] ?? null,
            'value_analysis' => (bool) ($review['value_analysis'] ?? false),
            'justification' => $justification,
            'risk_factors' => $review['risk_factors'] ?? [],
        ];
    }

    /**
     * Une alternative n'est retenue que si le marché et la sélection existent.
     * La probabilité Python est relue sur le marché déjà calculé. Sinon
     * l'estimation reste identifiée comme telle, sans probabilité Python.
     */
    private function resolveAlternative(?array $proposal, array $candidates, ?array $python): ?array
    {
        if (! is_array($proposal)) {
            return null;
        }

        $matched = null;
        $key = $proposal['candidate_key'] ?? null;
        if (is_string($key) && $key !== '') {
            $matched = collect($candidates)->firstWhere('candidate_key', $key);
        }
        if (! $matched && is_string($proposal['market'] ?? null) && is_string($proposal['selection'] ?? null)) {
            $matched = collect($candidates)->first(fn (array $candidate): bool => $candidate['market'] === $proposal['market']
                && $candidate['selection'] === $proposal['selection']);
        }

        if ($matched && $python && ($matched['candidate_key'] ?? null) === ($python['candidate_key'] ?? null)) {
            return null;
        }

        $justification = (string) ($proposal['justification'] ?? $proposal['alternative_reason'] ?? $proposal['reasoning'] ?? '');
        $risks = array_values(array_filter((array) ($proposal['risk_factors'] ?? $proposal['risks'] ?? []), 'is_string'));
        $valueRequested = (bool) ($proposal['value_analysis'] ?? false);

        if ($matched) {
            // Rejet strict si le marché sous-jacent a une couverture nulle, un statut insuffisant ou une probabilité triviale
            if (($matched['coverage'] ?? '') === 'none'
                || in_array($matched['market_status'] ?? '', ['insufficient', 'unsupported'], true)
                || (float) ($matched['probability'] ?? 0) > 0.82
            ) {
                return null;
            }

            $bookmaker = ($matched['odds_source'] ?? null) === 'bookmaker';
            if ($valueRequested && ! $bookmaker) {
                $risks[] = 'value_analysis_without_bookmaker_odds';
            }

            return [
                'candidate_key' => $matched['candidate_key'],
                'market' => $matched['market'],
                'selection' => $matched['selection'],
                'label' => $matched['label'],
                'line' => $matched['line'],
                'probability' => $matched['probability'],
                'origin' => 'PYTHON',
                'ai_probability' => null,
                'odds' => $matched['odds'] ?? null,
                'odds_source' => $matched['odds_source'] ?? null,
                'justification' => $justification,
                'risks' => array_values(array_unique($risks)),
                'technically_valid' => ! ($valueRequested && ! $bookmaker),
                'market_recognized' => true,
            ];
        }

        $market = is_string($proposal['market'] ?? null) ? $proposal['market'] : null;
        $selection = is_string($proposal['selection'] ?? null) ? $proposal['selection'] : null;
        if (! $this->selectionIsRecognized($market, $selection)) {
            return null;
        }

        $aiProbability = is_numeric($proposal['probability'] ?? null) ? (float) $proposal['probability'] : null;
        if ($aiProbability !== null && ($aiProbability <= 0 || $aiProbability >= 1)) {
            $aiProbability = null;
        }
        $risks[] = 'python_probability_unavailable';

        return [
            'candidate_key' => $market.':'.$selection,
            'market' => $market,
            'selection' => $selection,
            'label' => is_string($proposal['label'] ?? null) ? $proposal['label'] : $selection,
            'line' => is_numeric($proposal['line'] ?? null) ? (float) $proposal['line'] : null,
            'probability' => null,
            'origin' => 'AI_ESTIMATE',
            'ai_probability' => $aiProbability,
            'odds' => null,
            'odds_source' => null,
            'justification' => $justification,
            'risks' => array_values(array_unique($risks)),
            'technically_valid' => false,
            'market_recognized' => true,
        ];
    }

    private function selectionIsRecognized(?string $market, ?string $selection): bool
    {
        if ($market === null || $selection === null || $selection === '') {
            return false;
        }

        return match ($market) {
            '1N2', '1x2', 'half_time_result', 'ht_1x2' => in_array($selection, ['home', 'draw', 'away'], true),
            'double_chance' => in_array($selection, ['1X', 'X2', '12'], true),
            'btts', 'both_teams_to_score' => $selection === 'yes',
            'half_time_btts' => in_array($selection, ['yes', 'no'], true),
            'clean_sheet', 'win_to_nil' => in_array($selection, ['home', 'away'], true),
            'totals', 'over_under', 'asian_totals', 'half_time_totals' => (bool) preg_match('/^(over|under)(?:_\d+_\d+|:\d+(?:\.\d+)?)$/i', $selection),
            'team_totals', 'team_total_goals', 'asian_team_totals' => (bool) preg_match('/^(home|away)_(OVER|UNDER|over|under)(?:_\d+(?:\.\d+)?|:\d+(?:\.\d+)?)$/i', $selection),
            'asian_handicap', 'european_handicap' => true,
            'result_total_combo', 'result_btts_combo', 'result_goals_combo', 'htft_combo', 'combos' => true,
            'corners', 'total_corners', 'cards', 'total_cards', 'offsides' => true,
            'players', 'anytime_goalscorer', 'player_carded' => true,
            'exact_score' => (bool) preg_match('/^\d+-\d+$/', $selection),
            default => false,
        };
    }

    /**
     * Cote bookmaker réelle d'une sélection, lue dans le contexte de cotes du
     * marché correspondant. Retourne null quand aucune cote réelle n'existe :
     * aucun prix n'est inventé ici.
     */
    private function marketOdds(string $market, string $selection, ?float $line, array $oddsContext): ?float
    {
        $canonical = MarketNormalizationService::normalizeMarketId($market);
        $value = null;

        if ($canonical === 'half_time_result') {
            $value = $oddsContext['half_time_result'][strtolower($selection)] ?? null;
        } elseif ($canonical === 'half_time_double_chance') {
            // Prix dérivé du résultat de mi-temps, comme la double chance du
            // match complet l'est du 1N2.
            $one = (float) ($oddsContext['half_time_result']['home'] ?? 0);
            $draw = (float) ($oddsContext['half_time_result']['draw'] ?? 0);
            $two = (float) ($oddsContext['half_time_result']['away'] ?? 0);
            $value = match (strtoupper($selection)) {
                '1X' => $one > 1 && $draw > 1 ? 1.0 / ((1.0 / $one) + (1.0 / $draw)) : null,
                'X2' => $draw > 1 && $two > 1 ? 1.0 / ((1.0 / $draw) + (1.0 / $two)) : null,
                '12' => $one > 1 && $two > 1 ? 1.0 / ((1.0 / $one) + (1.0 / $two)) : null,
                default => null,
            };
        } elseif ($canonical === 'half_time_totals' || $canonical === 'totals') {
            $lineKey = $line !== null ? (string) (float) $line : null;
            $direction = preg_match('/^(over|under)/i', $selection, $parts) ? strtolower($parts[1]) : null;
            $book = $canonical === 'half_time_totals'
                ? (array) ($oddsContext['half_time_totals'] ?? [])
                : (array) ($oddsContext['totals'] ?? []);
            $value = $lineKey !== null && $direction !== null ? ($book[$lineKey][$direction] ?? null) : null;
        } elseif ($canonical === 'team_totals') {
            // `home:under_1_5` et `HOME_UNDER_1.5` désignent la même ligne.
            if (preg_match('/^(home|away)[:_](over|under)[:_]?(\d+)[._](\d+)$/i', $selection, $parts)) {
                $key = strtolower($parts[1]).'_'.strtolower($parts[2]).'@'.$parts[3].'.'.$parts[4];
                $value = $oddsContext['team_totals'][$key] ?? null;
            }
        }

        return is_numeric($value) && (float) $value > 1.01 ? (float) $value : null;
    }

    /**
     * Identifiants de marché équivalents renvoyés par le moteur Python.
     */
    private function canonicalMarketId(string $market): string
    {
        return match (strtolower(trim($market))) {
            '1x2', 'h2h', 'result' => '1N2',
            'team_total_goals' => 'team_totals',
            'asian_team_total_goals' => 'asian_team_totals',
            'both_teams_to_score' => 'btts',
            default => $market,
        };
    }

    /**
     * Sélection principale classée « prudent » par le moteur de marchés.
     * Elle sert de sélection publiée lorsqu'une revue valide le pronostic.
     */
    private function primaryClassifiedCandidate(array $result, array $context = []): ?array
    {
        $categories = $result['market_categories'] ?? null;
        if (! is_array($categories)) {
            return null;
        }

        $secondary = null;
        $fallback = null;
        $matchId = (string) ($context['match_id'] ?? $result['match_id'] ?? '');
        $preferredMarket = $matchId !== '' ? $this->primaryRotationMarket($matchId) : null;
        // Le total de buts de la 2e mi-temps n'est plus le pronostic principal
        // dès qu'un autre marché présentable existe : sa probabilité
        // mécaniquement élevée remplissait seule la catégorie « prudent »
        // (le résultat, le BTTS ou le total du match, à 50-60 %, restaient
        // classés en « équilibré »). Il reste publiable en dernier recours.
        $items = array_merge(
            is_array($categories['prudent'] ?? null) ? $categories['prudent'] : [],
            is_array($categories['equilibre'] ?? null) ? $categories['equilibre'] : [],
        );

        $ceiling = (float) config('services.hybrid_prediction.publish_probability_ceiling', 0.82);

        foreach ($items as $item) {
            if (! is_array($item)
                || empty($item['market_id'])
                || empty($item['selection'])
                || ! is_numeric($item['probability'] ?? null)) {
                continue;
            }
            if (MarketNormalizationService::isRetiredMarket($item['market_id'] ?? null, $item['family'] ?? null)) {
                continue;
            }
            if (($item['coverage'] ?? 'full') === 'none'
                || in_array($item['market_status'] ?? 'supported', ['insufficient', 'unsupported'], true)
                || (is_numeric($item['reliability'] ?? null) && (float) $item['reliability'] < 0.35)) {
                continue;
            }
            $prob = (float) $item['probability'];
            if ($prob > $ceiling) {
                continue;
            }

            $m = strtolower(trim((string) $item['market_id']));
            $s = strtolower(trim((string) $item['selection']));
            $line = isset($item['line']) && is_numeric($item['line']) ? (float) $item['line'] : null;
            if (in_array($m, ['totals', 'total_goals'], true)
                && (in_array($line, [0.5, 5.5], true)
                    || in_array($s, ['over_0_5', 'under_0_5', 'over_5_5', 'under_5_5', 'under_4_5'], true))) {
                continue;
            }
            if (in_array($m, ['team_totals', 'team_total_goals'], true)
                && (in_array($line, [0.5, 5.5], true)
                    || preg_match('/^(home|away)[_:](over|under)[_:](0[._]5|5[._]5)$/i', $s))) {
                continue;
            }

            $candidate = $this->withPythonOrigin([
                'candidate_key' => $item['market_id'].':'.$item['selection'],
                'market' => (string) $item['market_id'],
                'selection' => (string) $item['selection'],
                'label' => (string) ($item['selection_label'] ?? $item['market_name'] ?? $item['selection']),
                'line' => $item['line'] ?? null,
                'probability' => (float) $item['probability'],
                'odds' => null,
                'coverage' => $item['coverage'] ?? null,
                'market_status' => $item['market_status'] ?? null,
                'family' => $item['family'] ?? null,
                'reliability' => $item['reliability'] ?? null,
            ]);

            // Le total de buts de la seconde mi-temps reste publiable, mais
            // seulement quand aucun autre marché prudent n'est présentable :
            // sa probabilité mécaniquement élevée en faisait le pronostic
            // principal de presque toutes les rencontres.
            if (MarketNormalizationService::isSecondaryMarket($item['market_id'] ?? null, $item['family'] ?? null)) {
                $secondary ??= $candidate;

                continue;
            }

            // Un "Plus de 1,5 but" reste un pronostic valable, mais il ne doit
            // plus être le choix par défaut quand un autre marché complet
            // (1N2, double chance, BTTS, buts par équipe) est présentable.
            $m = strtolower(trim((string) $item['market_id']));
            $line = isset($item['line']) && is_numeric($item['line']) ? (float) $item['line'] : null;
            if (in_array($m, ['totals', 'total_goals'], true) && $line !== null && $line <= 1.5) {
                $secondary ??= $candidate;

                continue;
            }

            if ($this->normalizedRotationMarket((string) $item['market_id']) === $preferredMarket) {
                return $candidate;
            }
            $fallback ??= $candidate;
        }

        // Le marché tournant (par exemple le BTTS) peut être absent du top 8
        // des catégories alors qu'il existe dans le calcul complet. On le
        // cherche dans tous les marchés complets avant de retomber sur le
        // premier candidat de catégorie ou sur un marché de période.
        $classicFallback = $this->primaryClassicFallback($result, $preferredMarket);
        if ($classicFallback !== null && $preferredMarket !== null
            && $this->normalizedRotationMarket((string) ($classicFallback['market'] ?? '')) === $preferredMarket) {
            return $classicFallback;
        }

        if ($fallback === null) {
            $fallback = $classicFallback;
        }

        return $fallback ?? $secondary;
    }

    /**
     * Repli sur les marchés complets calculés par le moteur quand les
     * catégories ne contiennent que des marchés de période (cas fréquent des
     * matchs à faible historique : le "total 2e mi-temps" sortait alors comme
     * pronostic principal).
     */
    private function primaryClassicFallback(array $result, ?string $preferredMarket): ?array
    {
        $candidates = $this->candidatesFromResult($result, []);
        $floor = (float) config('services.hybrid_prediction.publish_probability_floor', 0.50);
        $ceiling = (float) config('services.hybrid_prediction.publish_probability_ceiling', 0.82);
        $pool = [];
        foreach ($candidates as $candidate) {
            if (! is_array($candidate)) {
                continue;
            }
            $market = (string) ($candidate['market'] ?? '');
            $family = $candidate['family'] ?? null;
            if (MarketNormalizationService::isRetiredMarket($market, is_string($family) ? $family : null)
                || MarketNormalizationService::isLowPriorityMarket($market, is_string($family) ? $family : null)
                || MarketNormalizationService::isSecondaryMarket($market, is_string($family) ? $family : null)) {
                continue;
            }
            $prob = (float) ($candidate['probability'] ?? 0);
            if ($prob < $floor || $prob > $ceiling) {
                continue;
            }
            if (($candidate['coverage'] ?? 'full') === 'none'
                || in_array($candidate['market_status'] ?? 'supported', ['insufficient', 'unsupported'], true)) {
                continue;
            }
            $line = isset($candidate['line']) && is_numeric($candidate['line']) ? (float) $candidate['line'] : null;
            if (in_array(strtolower($market), ['totals', 'total_goals'], true) && $line !== null && $line <= 1.5) {
                continue;
            }
            $pool[] = $candidate;
        }

        if ($pool === []) {
            return null;
        }
        if ($preferredMarket !== null) {
            foreach ($pool as $candidate) {
                if ($this->normalizedRotationMarket((string) ($candidate['market'] ?? '')) === $preferredMarket) {
                    return $this->withReliability($candidate);
                }
            }
        }
        usort($pool, fn (array $a, array $b): int => (float) ($b['probability'] ?? 0) <=> (float) ($a['probability'] ?? 0));

        return $this->withReliability($pool[0]);
    }

    private function withPythonOrigin(array $candidate): array
    {
        $candidate['origin'] = 'PYTHON';
        $candidate['origin_label'] = 'Python';

        return $candidate;
    }

    private function qualityRisks(float $quality): array
    {
        if ($quality >= 58) {
            return [];
        }

        return ['data_quality_below_validation_threshold', 'limited_data_mode'];
    }

    private function displayPython(?array $candidate): ?array
    {
        if (! is_array($candidate) || empty($candidate['market']) || empty($candidate['selection'])) {
            return null;
        }

        $probability = is_numeric($candidate['probability'] ?? null) ? (float) $candidate['probability'] : null;

        return [
            'market' => $candidate['market'],
            'selection' => $candidate['selection'],
            'label' => $candidate['label'] ?? $candidate['selection'],
            'probability' => $probability,
            'probability_label' => $probability === null ? 'Non calculée' : $this->percentLabel($probability),
            'origin' => 'PYTHON',
            'origin_label' => 'Python',
            'high_confidence' => (bool) ($candidate['high_confidence'] ?? false),
            'calibration_status' => $candidate['calibration_status'] ?? 'insufficient_sample',
            'calibration_label' => $candidate['calibration_label'] ?? 'Non suffisamment calibré',
        ];
    }

    private function displayAlternative(?array $alternative): ?array
    {
        if (! is_array($alternative)) {
            return null;
        }

        $origin = ($alternative['origin'] ?? '') === 'PYTHON' ? 'PYTHON' : 'AI_ESTIMATE';
        $probability = $origin === 'PYTHON' && is_numeric($alternative['probability'] ?? null)
            ? (float) $alternative['probability']
            : null;
        $aiProbability = is_numeric($alternative['ai_probability'] ?? null) ? (float) $alternative['ai_probability'] : null;

        return [
            'market' => $alternative['market'] ?? null,
            'selection' => $alternative['selection'] ?? null,
            'label' => $alternative['label'] ?? ($alternative['selection'] ?? ''),
            'probability' => $probability,
            'probability_label' => $probability === null ? 'Non calculée par Python' : $this->percentLabel($probability),
            'ai_probability' => $aiProbability,
            'ai_probability_label' => $aiProbability === null ? null : $this->percentLabel($aiProbability),
            'origin' => $origin,
            'origin_label' => $origin === 'PYTHON' ? 'Python' : 'Estimation IA',
            'justification' => (string) ($alternative['justification'] ?? ''),
            'risks' => array_values(array_filter((array) ($alternative['risks'] ?? []), 'is_string')),
            'technically_valid' => (bool) ($alternative['technically_valid'] ?? false),
            'market_recognized' => (bool) ($alternative['market_recognized'] ?? false),
            'odds' => ($alternative['odds_source'] ?? null) === 'bookmaker' ? ($alternative['odds'] ?? null) : null,
            'odds_source' => ($alternative['odds_source'] ?? null) === 'bookmaker' ? 'bookmaker' : null,
        ];
    }

    private function percentLabel(float $probability): string
    {
        return number_format($probability * 100, 1, ',', ' ').' %';
    }
}
