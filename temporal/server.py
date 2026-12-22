"""Serveur Temporal local (developpement) avec sa Web UI.

Lancement (depuis la racine du depot) :
    python temporal/server.py

Le serveur ecoute sur localhost:7233 et la Web UI sur http://localhost:8233.
L'historique est garde en memoire : il est perdu a l'arret du serveur.
Ctrl+C ou SIGTERM arretent proprement le serveur.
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
import signal
from datetime import timedelta

from temporalio.testing import WorkflowEnvironment


async def main() -> None:
    env = await WorkflowEnvironment.start_local(
        dev_server_download_version="v1.10.1",
        dev_server_startup_timeout=timedelta(minutes=1),
        port=7233,
        ui=True,
        ui_port=8233,
    )
    print("Serveur Temporal local demarre. Web UI : http://localhost:8233")
    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for sig in (signal.SIGINT, signal.SIGTERM):
        try:
            loop.add_signal_handler(sig, stop.set)
        except (NotImplementedError, RuntimeError, ValueError):
            # Windows : Ctrl+C passe par KeyboardInterrupt, pas par ce mecanisme.
            pass
    try:
        await stop.wait()
    finally:
        await env.shutdown()


if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass