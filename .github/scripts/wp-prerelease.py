#!/usr/bin/env python3
"""Resolve the current WordPress Beta/RC tag, or fall back to nightly between RC cycles."""

import argparse
import json
import os
from pathlib import Path
import re
import sys
import time
import urllib.error
import urllib.request


STABLE_API = "https://api.wordpress.org/core/version-check/1.7/"
BETA_API = "https://api.wordpress.org/core/version-check/1.7/?channel=beta"
STABLE_RE = re.compile(r"^(\d+)\.(\d+)(?:\.(\d+))?$")
PRERELEASE_RE = re.compile(r"^(\d+)\.(\d+)(?:\.(\d+))?-(beta|RC)(\d+)$", re.IGNORECASE)


def parse_stable(version):
    match = STABLE_RE.fullmatch(version or "")
    if not match:
        return None
    major, minor, patch = int(match[1]), int(match[2]), int(match[3] or 0)
    return ((major, minor, patch), (3, 0))


def parse_prerelease(version):
    match = PRERELEASE_RE.fullmatch(version or "")
    if not match:
        return None
    major, minor, patch = int(match[1]), int(match[2]), int(match[3] or 0)
    stage = 1 if match[4].lower() == "beta" else 2
    return ((major, minor, patch), (stage, int(match[5])))


def fetch_json(url, attempts=3):
    last_error = None
    for attempt in range(1, attempts + 1):
        try:
            request = urllib.request.Request(url, headers={"Accept": "application/json", "User-Agent": "bulk-password-reset-ci/1.0"})
            with urllib.request.urlopen(request, timeout=15) as response:
                raw = response.read(500_000)
            return json.loads(raw.decode("utf-8"))
        except (OSError, urllib.error.URLError, ValueError) as error:
            last_error = error
            if attempt < attempts:
                time.sleep(attempt)
    raise ValueError(f"Cannot query {url}: {last_error}")


def select_target(stable_payload, beta_payload):
    stable_offers = stable_payload.get("offers") if isinstance(stable_payload, dict) else None
    beta_offers = beta_payload.get("offers") if isinstance(beta_payload, dict) else None
    if not isinstance(stable_offers, list) or not isinstance(beta_offers, list):
        raise ValueError("Invalid WordPress version-check response structure")

    stable_keys = []
    for offer in stable_offers:
        if isinstance(offer, dict) and offer.get("response") == "upgrade":
            parsed = parse_stable(str(offer.get("current") or offer.get("version") or ""))
            if parsed:
                stable_keys.append(parsed)
    if not stable_keys:
        raise ValueError("No valid stable WordPress version found in version-check response")
    highest_stable = max(stable_keys)

    candidates = []
    for offer in beta_offers:
        if not isinstance(offer, dict) or offer.get("response") not in {"development", "autoupdate"}:
            continue
        raw_version = str(offer.get("current") or offer.get("version") or "").strip()
        parsed = parse_prerelease(raw_version)
        if parsed and parsed > highest_stable:
            # Canonicalize beta/RC casing so wp core download receives the standard tag format.
            match = PRERELEASE_RE.fullmatch(raw_version)
            prefix = f"{match[1]}.{match[2]}" + (f".{match[3]}" if match[3] else "")
            label = "beta" if match[4].lower() == "beta" else "RC"
            candidates.append((parsed, f"{prefix}-{label}{int(match[5])}"))

    if candidates:
        return max(candidates, key=lambda item: item[0])[1]
    return "nightly"


def resolve(requested="auto", fetcher=fetch_json):
    choice = (requested or "auto").strip()
    if choice == "auto":
        return select_target(fetcher(STABLE_API), fetcher(BETA_API))
    if choice == "nightly":
        return "nightly"
    if parse_prerelease(choice):
        match = PRERELEASE_RE.fullmatch(choice)
        prefix = f"{match[1]}.{match[2]}" + (f".{match[3]}" if match[3] else "")
        label = "beta" if match[4].lower() == "beta" else "RC"
        return f"{prefix}-{label}{int(match[5])}"
    raise ValueError(f"Unsupported pre-release selector: {choice}")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--requested", default="auto")
    args = parser.parse_args()
    try:
        target = resolve(args.requested)
    except ValueError as error:
        print(f"WordPress pre-release resolution failed: {error}", file=sys.stderr)
        return 1
    output_path = os.environ.get("GITHUB_OUTPUT")
    if output_path:
        with Path(output_path).open("a", encoding="utf-8") as handle:
            handle.write(f"target={target}\n")
    print(f"Resolved WordPress pre-release target: {target}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
