@echo off
chcp 65001 > nul
rem Lance scripts\clean-docker-space.ps1 (auto-elevation incluse pour diskpart).
rem Options : -SkipCompact (prune + fstrim seulement), -NoPause
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0clean-docker-space.ps1" %*
