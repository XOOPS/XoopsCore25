#!/usr/bin/env bash
# Runs the site smoke test once per PHP binary and prints one summary line each.
#
# Usage: XOOPS25_SMOKE_DATABASE=xoops25_smoke tests/smoke/run-all.sh [php-binary ...]
#
# With no arguments it uses the PHP binaries listed in XOOPS25_SMOKE_PHPS
# (space separated), or the WAMP layout under C:/wamp64/bin/php.
# Each binary also runs the built-in server, so every run tests one version.
# Output of each run goes to $XOOPS25_SMOKE_OUT/smoke-<version>.log
# (default: the system temporary directory).

set -u
here="$(cd "$(dirname "$0")" && pwd)"
out="${XOOPS25_SMOKE_OUT:-${TMPDIR:-/tmp}}"
mkdir -p "$out"

if [[ "$#" -gt 0 ]]; then
    phps=("$@")
elif [[ -n "${XOOPS25_SMOKE_PHPS:-}" ]]; then
    read -r -a phps <<< "$XOOPS25_SMOKE_PHPS"
else
    phps=()
    for v in php7.4.33 php8.0.30 php8.1.31 php8.2.0 php8.3.0 php8.4.0 php8.5.0 php8.6.0; do
        [[ -x "/c/wamp64/bin/php/$v/php.exe" ]] && phps+=("/c/wamp64/bin/php/$v/php.exe")
    done
fi

# A matrix that ran nothing must not pass.
if [[ -z "${XOOPS25_SMOKE_DATABASE:-}" ]]; then
    echo "Set XOOPS25_SMOKE_DATABASE to an explicitly disposable database." >&2
    exit 2
fi
if [[ "${#phps[@]}" -eq 0 ]]; then
    echo "No PHP binaries: pass them as arguments or in XOOPS25_SMOKE_PHPS." >&2
    exit 2
fi

status=0
for php in "${phps[@]}"; do
    # A startup warning (a missing extension DLL) can precede the output: keep the marked line only.
    version="$("$php" -d xdebug.mode=off -r 'echo "\nPHPVERSION=", PHP_VERSION, "\n";' 2>/dev/null | sed -n 's/^PHPVERSION=//p' | tr -d '\r')"
    log="$out/smoke-$version.log"
    "$php" -d xdebug.mode=off -d opcache.enable_cli=0 "$here/run.php" > "$log" 2>&1
    code=$?
    [[ "$code" -ne 0 ]] && status=1
    # Only a run that reached the summary line checked the site.
    grep -q "distinct PHP problem" "$log" || status=1
    echo "$(tail -n 1 "$log")  [exit $code, log $log]"
done
exit "$status"
