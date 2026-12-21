#!/usr/bin/env bash
# CI helper (since 2.10.0): the example of docs/USAGE.md that takes its tokens from TimeTrackBundle runs against the real
# bundle (tests/Integration/TimeTrack). TimeTrackBundle is not in composer.json: it needs nowo-tech/transaction-doctrine
# 1.9.1, above the lowest version the vault supports, and the dependency-floor job tests that one. Without it the test
# skips.
set -euo pipefail

CONSTRAINT="${TIME_TRACK_CONSTRAINT:-^2.13}"

echo "Requiring nowo-tech/time-track-bundle ${CONSTRAINT} for require-dev"
composer require --dev "nowo-tech/time-track-bundle:${CONSTRAINT}" --with-all-dependencies --no-interaction --no-progress --prefer-dist
