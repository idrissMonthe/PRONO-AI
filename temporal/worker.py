"""Worker Temporal : execute les activites du workflow de reglement.

Lancement (depuis la racine du depot, serveur local demarre a cote) :
    python temporal/worker.py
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
from concurrent.futures import ThreadPoolExecutor

from temporalio.client import Client
from temporalio.envconfig import ClientConfig
from temporalio.worker import Worker

import activities
from workflows import TASK_QUEUE, PredictionSettlementWorkflow


async def main() -> None:
    config = ClientConfig.load_client_connect_config()
    config.setdefault("target_host", "localhost:7233")
    client = await Client.connect(**config)
    with ThreadPoolExecutor() as activity_executor:
        worker = Worker(
            client,
            task_queue=TASK_QUEUE,
            workflows=[PredictionSettlementWorkflow],
            activities=[
                activities.devig_bookmaker_odds,
                activities.build_score_grid,
                activities.extract_market_probabilities,
                activities.settle_prediction,
            ],
            activity_executor=activity_executor,
        )
        print(f"Worker Temporal connecte a {config['target_host']} sur la file {TASK_QUEUE}. Ctrl+C pour arreter.")
        await worker.run()


if __name__ == "__main__":
    asyncio.run(main())