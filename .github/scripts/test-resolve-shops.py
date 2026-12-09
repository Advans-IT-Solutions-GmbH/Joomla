#!/usr/bin/env python3
"""Offline contract tests for the J2Commerce 6 resolver in .github/actions/resolve-shops.

The lanes test the newest J2Commerce 6 state that upstream's own build accepts. Upstream main can
stay misaligned for weeks (6.7.0 SQL under a 6.6.6 manifest from 2026-11-19), and on 2026-12-08 the
last aligned commit fell out of a 50-commit window and every shop-dependent run went red. The
resolver therefore walks a wider window, takes the newest aligned state at or above the floor, and
says plainly when that is a fallback rather than the tip.
"""

import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
ACTION = ROOT / ".github/actions/resolve-shops/action.yml"


def resolver_script():
    """The J2Commerce 6 part of the step `Resolve latest shop releases` (up to the J2Store 4 part)."""
    text = ACTION.read_text(encoding="utf-8")
    start = text.index("      run: |\n")
    end = text.index("# The newest published 4.x release", start)
    return text[start:end]


class J2CommerceResolverFallbackTest(unittest.TestCase):
    def setUp(self):
        self.script = resolver_script()

    def test_window_is_wide_enough_and_one_value(self):
        match = re.search(r"^        MAX_COMMITS=(\d+)$", self.script, re.M)
        self.assertIsNotNone(match, "MAX_COMMITS must be declared once in the resolver")
        self.assertGreaterEqual(int(match.group(1)), 300)
        # Fetch depth and walk length come from the same value, otherwise the walk ends early
        # (shallow history) or the fetch pulls commits the walk never reads.
        self.assertIn('fetch -q --depth="$MAX_COMMITS" origin main', self.script)
        self.assertIn('rev-list --first-parent --max-count="$MAX_COMMITS" HEAD', self.script)
        self.assertNotRegex(self.script, r"--depth=\d|--max-count=\d", "no literal window left beside MAX_COMMITS")

    def test_no_pinned_upstream_sha(self):
        # Fallback, not pin: the resolver must pick the tip again once upstream is aligned.
        self.assertNotRegex(self.script, r"\b[0-9a-f]{9,40}\b")
        self.assertIn('if [ "$resolved" = "$tip" ]; then', self.script)

    def test_floor_is_kept(self):
        text = ACTION.read_text(encoding="utf-8")
        self.assertRegex(text, r"j2c6-min-version:(?:.|\n)*?default: '6\.6\.1'")

    def test_fallback_is_reported_in_log_annotation_and_summary(self):
        self.assertIn("::warning title=J2Commerce 6 fallback state::", self.script)
        self.assertIn('>> "$GITHUB_STEP_SUMMARY"', self.script)
        self.assertIn("FALLBACK:", self.script)
        line = self.script.split("FALLBACK:", 1)[1].split("\n", 1)[0]
        for field in ("$resolved_date", "$resolved_ver", "$resolved_pos", "$tip"):
            with self.subTest(field=field):
                self.assertIn(field, line)

    def test_position_counts_every_skipped_commit(self):
        loop = self.script.split("for sha in $(git -C", 1)[1].split("\n        done\n", 1)[0]
        body = [line.strip() for line in loop.split("\n")[1:] if line.strip() and not line.strip().startswith("#")]
        self.assertEqual(body[0], "pos=$((pos + 1))", "count before the first `continue`")


if __name__ == "__main__":
    unittest.main()
