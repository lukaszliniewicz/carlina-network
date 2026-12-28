"""The fresh-site check finds every table that the plugin creates."""

from __future__ import annotations

import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "tests" / "fresh-site"))
import tables  # noqa: E402  # pyright: ignore[reportMissingImports]

PLUGIN = ROOT / "wp-content" / "plugins" / "iarf-network"


class TablesTest(unittest.TestCase):
    def test_every_name_is_found_in_any_order_of_the_files(self) -> None:
        files = {
            path.relative_to(PLUGIN).as_posix(): path.read_text("utf-8", "replace")
            for path in sorted((PLUGIN / "inc").rglob("*.php"))
            if not {"tests", "vendor", "node_modules"} & set(path.parts)
        }
        found = []
        for order in (files, dict(reversed(files.items()))):
            resolved, unresolved, _excluded = tables.resolve_sources(order)
            self.assertEqual([], [(site.file, site.line) for site in unresolved])
            found.append({name for site in resolved for name in site.names})
        self.assertEqual(found[0], found[1])
        # Their names come from a constant with a variable key.
        self.assertIn("{prefix}iarf_group_contacts", found[0])


if __name__ == "__main__":
    unittest.main()
