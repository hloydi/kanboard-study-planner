@echo off
cd /d "%~dp0"
title Study Planner - Kanboard
powershell.exe -NoProfile -ExecutionPolicy Bypass -File ".\scripts\dev.ps1" defense -Port 8018
if errorlevel 1 pause
