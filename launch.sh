#!/bin/bash
# launch.sh
# Runs the export inside vopono. Each vopono exec gets a fresh IP, so each retry rotates the IP.
# Usage: ./launch.sh
#
# Exit codes of php_commands.sh:
#   0  success
#   2  check_mycanal.php failed (IP blocked before starting)  -> new IP, same mode
#   3  provider blocked during the export (state saved)       -> new IP, relaunch with --resume
#      (the 10 MyCanal checks are done again before resuming, as check_mycanal.php runs first)
#   *  any other failure (ex: exit code 1)                    -> new IP, restart from the beginning

MAX_RETRIES=10
MODE=""

for i in $(seq 1 $MAX_RETRIES); do
    echo "[launch] Attempt $i / $MAX_RETRIES — starting VPN session (mode: ${MODE:-full})..."

    vopono exec -i eth0 --custom "./openvpn.ovpn" \
        "./php_commands.sh $MODE --exit-on-block"

    EXIT_CODE=$?

    if [ $EXIT_CODE -eq 0 ]; then
        echo "[launch] Export completed successfully."
        exit 0
    elif [ $EXIT_CODE -eq 2 ]; then
        echo "[launch] MyCanal blocked before start on attempt $i, rotating IP..."
    elif [ $EXIT_CODE -eq 3 ]; then
        echo "[launch] Provider blocked during the export on attempt $i, rotating IP and resuming..."
        MODE="--resume"
    else
        echo "[launch] Export failed with exit code $EXIT_CODE. Restarting from the beginning with a new IP..."
        MODE=""
    fi
done

# All retries exhausted — finish anyway: the blocking provider is disabled instead of stopping the export
echo "[launch] Still blocked after $MAX_RETRIES attempts, running the export anyway (blocking providers disabled)..."
vopono exec -i eth0 --custom "./openvpn.ovpn" "php manager.php export $MODE --no-exit-on-block"
