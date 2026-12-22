<?php

namespace Tests\Unit;

use App\Services\FootballData\FootballDataService;
use PHPUnit\Framework\TestCase;

class TeamNameMatchingTest extends TestCase
{
    public function test_a_source_may_name_the_same_club_with_a_shorter_name(): void
    {
        $this->assertTrue(FootballDataService::teamNamesAreEquivalent('Feyenoord', 'Feyenoord Rotterdam'));
        $this->assertTrue(FootballDataService::teamNamesAreEquivalent('PSV', 'PSV Eindhoven'));
        $this->assertTrue(FootballDataService::teamNamesAreEquivalent('Cambuur', 'SC Cambuur-Leeuwarden'));
        $this->assertTrue(FootballDataService::teamNamesAreEquivalent('SpVgg Greuther Fürth', 'Greuther Furth'));
        $this->assertTrue(FootballDataService::teamNamesAreEquivalent('FC Twente', "FC Twente '65"));
    }

    public function test_two_different_clubs_are_never_the_same_team(): void
    {
        $this->assertFalse(FootballDataService::teamNamesAreEquivalent('Real Madrid', 'Real Madrid Castilla'));
        $this->assertFalse(FootballDataService::teamNamesAreEquivalent('Manchester City', 'Manchester United'));
        $this->assertFalse(FootballDataService::teamNamesAreEquivalent('Bayern Munich', 'Borussia Dortmund'));
        $this->assertFalse(FootballDataService::teamNamesAreEquivalent('', 'Feyenoord'));
    }
}
