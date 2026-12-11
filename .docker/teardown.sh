#!/usr/bin/env bash
# Remove the test stacks completely: containers, volumes, project network.
# Rebuild any time with setup.sh. The shared dev-proxy network and the images stay.
set -euo pipefail
cd "$(dirname "$0")"

for file in docker-compose.yml docker-compose.j6.yml; do
  echo "==> $file: down -v"
  docker compose -f "$file" down -v --remove-orphans
done
