"""Starter Temporal : demarre un workflow de reglement et imprime son resultat.

Lancement (depuis la racine du depot, serveur et worker demarres a cote) :
    python temporal/starter.py

Ce script execute les vraies etapes du service ai-service (calculs locaux,
aucun appel reseau) ; les resultats s'affichent dans la Web UI.
"""
from __future__ import annotations

try:
    import temporalio  # noqa: F401
except ImportError:
    # Lance hors du .venv : on se relance avec l'interpreteur du .venv du projet.
    import os
    import subprocess
    import sys
    from pathlib import Path

    _script = Path(__file__).resolve()
    _venv_python = _script.parents[1] / (
        os.path.join(".venv", "Scripts", "python.exe") if os.name == "nt" else os.path.join(".venv", "bin", "python")
    )
    if not _venv_python.exists():
        raise SystemExit(
            "temporalio est absent et le .venv du projet est introuvable : "
            "creez .venv puis installez ai-service/requirements.txt."
        )
    if os.name == "nt":
        raise SystemExit(subprocess.call([str(_venv_python), str(_script), *sys.argv[1:]]))
    os.execv(str(_venv_python), [str(_venv_python), str(_script), *sys.argv[1:]])

import asyncio
import json

from temporalio.client import Client
from temporalio.envconfig import ClientConfig

from workflows import TASK_QUEUE, PredictionSettlementWorkflow

# Exemple de reglement : cote 1X2 d'un bookmaker, buts attendus du modele,
# resultat final du match. Aucun secret n'est passe au workflow.
SETTLEMENT_REQUEST = {
    "match_id": "demo-1x2-001",
    "odds": [1.85, 3.40, 4.20],
    "method": "shin",
    "lambda_home": 1.65,
    "lambda_away": 1.05,
    "rho": -0.04,
    "outcome": "HOME",
}


async def main() -> None:
    config = ClientConfig.load_client_connect_config()
    config.setdefault("target_host", "localhost:7233")
    client = await Client.connect(**config)
    workflow_id = f"settlement-{SETTLEMENT_REQUEST['match_id']}"
    handle = await client.start_workflow(
        PredictionSettlementWorkflow.run,
        SETTLEMENT_REQUEST,
        id=workflow_id,
        task_queue=TASK_QUEUE,
    )
    print(f"Workflow demarre : {workflow_id}")
    print(f"Suivi dans la Web UI : http://localhost:8233/namespaces/default/workflows/{workflow_id}")
    result = await handle.result()
    print("Resultat du workflow :")
    print(json.dumps(result, indent=2, ensure_ascii=False))


if __name__ == "__main__":
    asyncio.run(main())