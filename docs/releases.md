# Releases

Every pull request merged into `main` gets one version tag and one GitHub Release, once CI passes on its exact merge commit. The release notes come from the pull request, and a `manifest.json` lists the versions tested on that commit. See the [package releases](https://github.com/offline-agency/filament-mongodb/releases).

## Choosing the version

Label the pull request with `release:major`, `release:minor` or `release:patch`. Without a label the release is a patch. Conflicting labels stop publication until you fix them.

## How publication works

1. A push to `main` starts the [Release workflow](../.github/workflows/release.yml). It runs CI on the pushed commit and records the result as the `release/ci` commit status. Merged pull requests from forks follow the same process.
2. A single publisher walks `main` in merge order, starting after the latest version. For each commit it confirms the merged pull request and checks its CI status.
   - Direct pushes and pull requests merged into another branch are skipped.
   - A commit is only skipped as a direct push after GitHub has answered successfully for every page of its pull request lookup. A failed or incomplete lookup stops publication at that commit, so later merges are never released first.
   - A missing or failed CI status also stops publication there.
3. For the current push, the workflow reserves the version and calls the [Offline Agency Conventional Release action](https://github.com/offline-agency/conventional-release-action/tree/ec74df5287edba2bd42e4a1f058948db4168bc2d). It then completes the notes and attaches the manifest. Earlier merges that were waiting are published first, in order.

Running the workflow twice is safe. An existing tag never moves, and a missing release or asset is completed. If two publishers race for a tag, the second one reads it again before choosing another version. `v0.1.0` anchors the existing history.

## Preview or resume a release

Open the [Release workflow](https://github.com/offline-agency/filament-mongodb/actions/workflows/release.yml) and select **Run workflow**.

| Goal | Inputs | Result |
| --- | --- | --- |
| Preview | Enable `dry_run` | Lists the planned tags, commits and any reason for waiting. |
| Resume an interrupted publication | Leave `sha` empty | Publishes pending merges and finishes missing assets. |
| Recover a missed CI run or a temporary failure | Set `sha` to the merge commit | Runs CI on that commit, records the result and continues. |
| Skip a broken merge that a later merge fixes | Set `sha` to the broken merge and enable `supersede` | That merge is never released, and later merges can proceed. |

A summary with `blocked=` names the merge and the reason. Wait for CI or re-run it, or fix the labels and dispatch again with an empty `sha`. A maintainer's `supersede` takes precedence over CI results. Otherwise any successful CI run on the commit is enough.

To preview locally, set `GITHUB_REPOSITORY` and a read-only `GITHUB_TOKEN` that can read commits, pull requests, tags, releases and statuses:

```bash
git fetch origin main
php scripts/release/release.php reconcile --history .git --main origin/main --dry-run
```

The [release tests](../tests/Release) use local Git repositories and a fake GitHub API: `vendor/bin/pest --testsuite=Release`.

The [weekly compatibility workflow](../.github/workflows/compatibility.yml) also tests the blog consumer against Auto Sync's current `develop` branch and records its exact revision.
