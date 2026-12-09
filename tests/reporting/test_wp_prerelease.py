"""Pre-release WordPress resolver must pick active Beta/RC tags safely or fall back to nightly."""

import importlib.util
import os
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch


SCRIPT = Path(__file__).resolve().parents[2] / ".github/scripts/wp-prerelease.py"
SPEC = importlib.util.spec_from_file_location("wp_prerelease", SCRIPT)
RESOLVER = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(RESOLVER)


class WpPrereleaseTest(unittest.TestCase):
    def payloads(self, stable_version, beta_offers):
        stable = {"offers": [{"response": "upgrade", "version": stable_version, "current": stable_version}]}
        beta = {"offers": beta_offers}
        return lambda url: beta if "channel=beta" in url else stable

    def test_selects_rc_when_newer_than_stable(self):
        fetcher = self.payloads("7.1.5", [
            {"response": "development", "version": "7.2-RC4", "current": "7.2-RC4"},
            {"response": "upgrade", "version": "7.1.5", "current": "7.1.5"},
        ])
        self.assertEqual("7.2-RC4", RESOLVER.resolve("auto", fetcher=fetcher))

    def test_selects_point_release_rc_when_newer_than_stable_major(self):
        fetcher = self.payloads("7.2", [
            {"response": "development", "version": "7.2.1-RC1", "current": "7.2.1-RC1"},
            {"response": "upgrade", "version": "7.2", "current": "7.2"},
        ])
        self.assertEqual("7.2.1-RC1", RESOLVER.resolve("auto", fetcher=fetcher))

    def test_falls_back_to_nightly_when_final_release_matches_or_exceeds_rc(self):
        for beta_offers in (
            [{"response": "upgrade", "version": "7.2", "current": "7.2"}],
            [{"response": "development", "version": "7.2-RC4", "current": "7.2-RC4"}],
            [{"response": "development", "version": "7.3-alpha-61234", "current": "7.3-alpha-61234"}],
        ):
            with self.subTest(beta_offers=beta_offers):
                fetcher = self.payloads("7.2", beta_offers)
                self.assertEqual("nightly", RESOLVER.resolve("auto", fetcher=fetcher))

    def test_explicit_selectors_are_validated_and_unsafe_inputs_rejected(self):
        self.assertEqual("nightly", RESOLVER.resolve("nightly"))
        self.assertEqual("7.2-RC4", RESOLVER.resolve("7.2-rc4"))
        self.assertEqual("7.3-beta2", RESOLVER.resolve("7.3-BETA2"))
        for invalid in ("latest", "7.2", "7.2-RC4;id", "../7.2-RC4", "7.2-RC4\nname=bad"):
            with self.subTest(invalid=invalid), self.assertRaises(ValueError):
                RESOLVER.resolve(invalid)

    def test_malformed_api_payload_fails_closed(self):
        for stable, beta in (({}, {"offers": []}), ({"offers": []}, {"offers": []})):
            with self.subTest(stable=stable), self.assertRaises(ValueError):
                RESOLVER.select_target(stable, beta)

    def test_main_writes_github_output_when_configured(self):
        with tempfile.TemporaryDirectory() as directory:
            output = Path(directory) / "github-output.txt"
            with patch.dict(os.environ, {"GITHUB_OUTPUT": str(output)}), patch("sys.argv", ["wp-prerelease.py", "--requested", "7.2-RC4"]):
                self.assertEqual(0, RESOLVER.main())
            self.assertEqual("target=7.2-RC4\n", output.read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
