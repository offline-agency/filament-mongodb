#!/usr/bin/env bash
# The shared action recognizes this annotation when completing a reserved release.
set -euo pipefail

[[ "${RELEASE_TAG:?}" =~ ^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$ ]]
[[ "${GITHUB_SHA:?}" =~ ^[0-9a-f]{40}$ ]]
git merge-base --is-ancestor "$GITHUB_SHA" refs/remotes/origin/main
git -c user.name='github-actions[bot]' -c user.email='41898282+github-actions[bot]@users.noreply.github.com' \
  tag -a "$RELEASE_TAG" "$GITHUB_SHA" -m "Release $RELEASE_TAG" -m 'Release-Workflow: Offline Agency Conventional Commits'
git -c core.hooksPath=/dev/null push origin "refs/tags/$RELEASE_TAG"
