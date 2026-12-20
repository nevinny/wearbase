import unittest
from unittest.mock import patch

from outbound import fetch
from report import document


def record(**kwargs):
    return dict(dict(start="2026-11-21", end="2026-12-18", name="Бренд & Co", slug="brand",
                     raw=10, filtered=7, organic=26, visits=28, users=20,
                     previous_visits=40, daily=[1]*28, phrases=[["бренд сайт", 10]]), **kwargs)


class ReportTest(unittest.TestCase):
    def test_display(self):
        report = document(record(name="<img src=x>"))
        self.assertIn("&lt;img src=x&gt;", report)
        self.assertIn("−30,0 %", report)
        self.assertIn("24.10.2026 — 20.11.2026", report)
        self.assertIn("12.12 – 18.12", report)
        self.assertIn("92,9 %", report)
        self.assertNotIn("mailto:", report)
        self.assertNotIn("utm_source", report)

    def test_suppressed(self):
        html = document(record(previous_visits=0, daily=[], phrases=[["личная фраза", 2]], filtered=0, raw=0))
        self.assertNotIn("личная фраза", html)
        self.assertIn("Нет доступных фраз", html)
        self.assertIn("Источники визитов", html)
        self.assertIn("нет базы", html)
        self.assertNotIn("по неделям", html)

    def test_invalid(self):
        for fields in [dict(slug="../"), dict(daily=[1]), dict(filtered=12),
                       dict(users=29), dict(organic=-1), dict(start="2026-11-22")]:
            with self.assertRaises(ValueError):
                document(record(**fields))

    @patch("outbound.subprocess.run")
    def test_read_only(self, run):
        with self.assertRaises(ValueError):
            fetch(["x'"], "2026-11-21", "2026-12-18")
        run.assert_not_called()
        run.return_value.returncode = 0
        run.return_value.stdout = '  WB|test|4142|5|3|ru|END  '
        row = fetch(["test"], "2026-11-21", "2026-12-18")["test"]
        self.assertEqual(row, dict(name="AB", raw=5, filtered=3, origin="ru"))
        call = run.call_args.args[0][-1]
        self.assertIn("SELECT CONCAT", call)
        self.assertIn("2026-12-19", call)
        self.assertIn("COUNT(DISTINCT brand_id)>=500", call)
