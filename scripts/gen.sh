#!/usr/bin/env bash
# Regenerates src/Gen from smounters-apps (public API only) and copies the reference vectors. Needs python3.
set -euo pipefail
cd "$(dirname "$0")/.."
src="${1:-../smounters-apps}"
python3 scripts/gen.py "$src/apps/docs-billing/gen/openapi.json" src/Gen
cp "$src/apps/docs-billing/sdk/vectors.json" tests/vectors.json
