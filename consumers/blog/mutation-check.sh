#!/usr/bin/env bash
# Mutation check on an installed blog consumer (consumers/blog/install.sh):
#   1. in a temporary copy, replace the bridge's updateWithSync() with a plain save: the consumer tests must fail,
#      and only on the inverse-copy title;
#   2. the untouched consumer must pass the same tests.
#
#   consumers/blog/mutation-check.sh <work-dir>      (the work-dir given to install.sh)
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
work="$1"
php="${PHP:-php}"
# the scenarios that change only the title: Livewire (categories omitted / unchanged) and the browser test
tests=(--filter "renames with the categories omitted|changes only the title|renames it and deletes it" tests/Feature/Filament/ArticleBridgeTest.php tests/Browser/ArticleBrowserTest.php)

mutant="$(mktemp -d)/blog"
cp -R "$work/blog" "$mutant"
"$php" "$here/mutation-check.php" "$mutant/vendor/offline-agency/filament-mongodb/src/AutoSync/MongoAutoSyncDriver.php" || exit 1

(cd "$mutant" && "$php" vendor/bin/pest --colors=never "${tests[@]}") > "$work/mutation-mutant.log" 2>&1
mutant_status=$?
(cd "$work/blog" && "$php" vendor/bin/pest --colors=never "${tests[@]}") > "$work/mutation-original.log" 2>&1
original_status=$?
rm -rf "$(dirname "$mutant")"

failures=$(grep -c "FAILED" "$work/mutation-mutant.log" || true)
# the line after each FAILED header is the assertion message
labelled=$(grep -A1 "FAILED" "$work/mutation-mutant.log" | grep -c "^  inverse copy title" || true)
echo "mutant:   exit ${mutant_status}, failed tests ${failures}, failures on the inverse-copy title ${labelled}"
grep -E "Tests:" "$work/mutation-mutant.log"
echo "original: exit ${original_status}"
grep -E "Tests:" "$work/mutation-original.log"

# every failing test of the mutant must fail on the labelled inverse-copy assertion, and nothing else
if [ "$mutant_status" -eq 0 ] || [ "$failures" -eq 0 ] || [ "$labelled" -ne "$failures" ] || [ "$original_status" -ne 0 ]; then
    echo "mutation check FAILED (logs: $work/mutation-*.log)" >&2
    exit 1
fi
echo "mutation check passed"
