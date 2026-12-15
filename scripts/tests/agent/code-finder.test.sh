#!/usr/bin/env bash
# CI discovers agent tooling launchers here; the acceptance fixture uses PHP/Git only.
set -euo pipefail
TEST_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
command -v php >/dev/null 2>&1 || { echo "code-finder: php not available" >&2; exit 2; }
exec php "$TEST_DIR/code-finder.test.php"
