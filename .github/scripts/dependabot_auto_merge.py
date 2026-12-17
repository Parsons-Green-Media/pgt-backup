"""Merge a Dependabot pull request after its test suite has passed.

Invoked by .github/workflows/dependabot-auto-merge.yml from a checkout of the
base branch. This script must not check out or run the pull request.
"""

import json
import os
import subprocess
import sys
import time

REPO = os.environ["REPO"]
PR = os.environ["PR_NUMBER"]
SHA = os.environ["HEAD_SHA"]
DEPLOY_WORKFLOW = os.environ.get("DEPLOY_WORKFLOW", "").strip()
DEPLOY_REF = os.environ.get("DEPLOY_REF", "").strip()

OWN_CHECK = "dependabot-auto-merge"
WAIT_SECONDS = 45 * 60
FIRST_CHECK_SECONDS = 8 * 60
POLL_SECONDS = 20
PASSING = {"success", "skipped", "neutral"}
FAILING = {"failure", "cancelled", "timed_out", "action_required", "startup_failure", "stale"}


def gh(*args, check=True, token=None):
    env = os.environ.copy()
    if token:
        env["GH_TOKEN"] = token
    result = subprocess.run(["gh", *args], capture_output=True, text=True, env=env)
    if check and result.returncode != 0:
        sys.stderr.write(result.stderr)
        raise SystemExit(result.returncode)
    return result


def gh_json(*args):
    return json.loads(gh(*args).stdout)


def snapshot():
    data = gh_json("api", f"repos/{REPO}/commits/{SHA}/check-runs?per_page=100")
    runs = []
    for run in data.get("check_runs", []):
        slug = (run.get("app") or {}).get("slug") or ""
        name = run.get("name") or ""
        if slug == "dependabot" or name == OWN_CHECK:
            continue
        runs.append({
            "name": name,
            "status": run.get("status") or "",
            "conclusion": run.get("conclusion") or "",
        })
    status = gh_json("api", f"repos/{REPO}/commits/{SHA}/status")
    return runs, status


def main():
    print(f"Waiting for the test suite on {SHA} (PR #{PR})", flush=True)
    started = time.time()
    deadline = started + WAIT_SECONDS
    first_deadline = started + FIRST_CHECK_SECONDS
    previous = None
    stable = 0

    while time.time() < deadline:
        runs, status = snapshot()
        pending = 0
        failed = []
        successes = 0
        for run in runs:
            conclusion = run["conclusion"]
            if run["status"] != "completed":
                pending += 1
            elif conclusion in FAILING:
                failed.append(f"{run['name']} ({conclusion})")
            elif conclusion == "success":
                successes += 1
            elif conclusion not in PASSING:
                failed.append(f"{run['name']} ({conclusion or run['status']})")

        status_count = status.get("total_count") or 0
        status_state = status.get("state") or ""
        if status_count:
            if status_state == "pending":
                pending += 1
            elif status_state in {"failure", "error"}:
                failed.append(f"commit status ({status_state})")
            elif status_state == "success":
                successes += 1

        signature = json.dumps(
            {"runs": runs, "status": [status_count, status_state]},
            sort_keys=True,
        )
        print(
            f"checks={len(runs)} success={successes} pending={pending} "
            f"failed={len(failed)} statuses={status_count}/{status_state or '-'}",
            flush=True,
        )

        if failed:
            print("Test suite failed. Leaving the pull request open.", flush=True)
            for item in failed:
                print(f"  {item}", flush=True)
            raise SystemExit(1)

        suite_reported = bool(runs) or bool(status_count)
        ready = pending == 0 and successes > 0 and suite_reported
        if not ready:
            stable = 0
            previous = signature
            if not suite_reported and time.time() > first_deadline:
                print("No test suite reported a result. Leaving the pull request open.", flush=True)
                raise SystemExit(1)
            time.sleep(POLL_SECONDS)
            continue

        if signature == previous:
            stable += 1
        else:
            stable = 1
            previous = signature
        if stable >= 2:
            break
        time.sleep(POLL_SECONDS)
    else:
        print("Timed out waiting for the test suite. Leaving the pull request open.", flush=True)
        raise SystemExit(1)

    pr = gh_json("pr", "view", PR, "--repo", REPO, "--json", "state,headRefOid")
    if pr["state"] != "OPEN":
        print(f"Pull request is {pr['state']}. Nothing to merge.", flush=True)
        return
    if pr["headRefOid"] != SHA:
        print("Pull request head moved. This run is stale.", flush=True)
        return

    repo = gh_json("api", f"repos/{REPO}")
    if repo.get("allow_squash_merge"):
        strategy = "--squash"
    elif repo.get("allow_merge_commit"):
        strategy = "--merge"
    elif repo.get("allow_rebase_merge"):
        strategy = "--rebase"
    else:
        print("This repository has no merge method enabled.", flush=True)
        raise SystemExit(1)

    print(f"Test suite passed. Merging PR #{PR} with {strategy}.", flush=True)
    merge_args = [
        "pr", "merge", PR, "--repo", REPO, strategy,
        "--delete-branch", "--match-head-commit", SHA,
    ]
    merged = gh(*merge_args, check=False)
    # GITHUB_TOKEN cannot merge a pull request that edits .github/workflows.
    # DEPENDABOT_MERGE_TOKEN is a PAT or GitHub App token with workflows permission.
    merge_token = os.environ.get("MERGE_TOKEN", "").strip()
    via_secret = False
    denied = "without `workflows` permission" in (merged.stderr or "")
    if merged.returncode != 0 and denied and merge_token:
        print(
            "The Actions token cannot merge a workflow file change. Retrying with the workflows token.",
            flush=True,
        )
        merged = gh(*merge_args, check=False, token=merge_token)
        via_secret = True
    if merged.returncode != 0:
        sys.stderr.write(merged.stderr or "")
        if denied and not merge_token:
            print(
                "This pull request changes a workflow file. The Actions token cannot merge it. "
                "Add a repository secret DEPENDABOT_MERGE_TOKEN (contents, pull requests, and workflows write) and re-run.",
                flush=True,
            )
        state = gh_json("pr", "view", PR, "--repo", REPO, "--json", "state")["state"]
        if state != "MERGED":
            raise SystemExit(merged.returncode or 1)
        print("Merged, but deleting the branch failed.", flush=True)

    # A user or GitHub App token starts push workflows itself. Dispatching deploy
    # as well would deploy twice. The Actions token does not start those workflows.
    if via_secret:
        print("Merged with the workflows token. The push starts the normal workflows.", flush=True)
        return

    if not DEPLOY_WORKFLOW or not DEPLOY_REF:
        print("No deploy workflow to start.", flush=True)
        return

    print(f"Starting {DEPLOY_WORKFLOW} on {DEPLOY_REF}.", flush=True)
    dispatched = gh(
        "workflow", "run", DEPLOY_WORKFLOW, "--repo", REPO, "--ref", DEPLOY_REF, check=False,
    )
    if dispatched.returncode != 0:
        sys.stderr.write(dispatched.stderr)
        print("The pull request merged, but the deploy workflow did not start.", flush=True)
        raise SystemExit(dispatched.returncode)


if __name__ == "__main__":
    main()
