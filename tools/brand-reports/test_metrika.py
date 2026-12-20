import os
import unittest
from unittest.mock import patch
from urllib.parse import parse_qs, urlsplit

from metrika import ENTRY, Metrika, _phrases


def row(name, count):
    return {"dimensions": [{"name": name}], "metrics": [count]}


class MetrikaTest(unittest.TestCase):
    def setUp(self):
        with patch.dict(os.environ, {"YANDEX_METRIKA_TOKEN": "test"}):
            self.client = Metrika(None, "123")

    def test_only_brand_landing(self):
        url = "https://wearbase.ru/ru/brands/test-1"
        pattern = ENTRY.format("test-1")
        for suffix in ("", "/", "?utm=campaign", "/?ysclid=value"):
            self.assertRegex(url + suffix, pattern)
        for other in (url + "-1", url + "/catalog", "http" + url[5:], url.replace(".ru", ".net")):
            self.assertNotRegex(other, pattern)
        with self.assertRaises(ValueError):
            self.client.report("slug'.*", "2026-12-01", "2026-12-02")

    @patch("metrika.urlopen")
    def test_sampled_data_rejected(self, request):
        request.return_value.__enter__.return_value.read.return_value = b'{"sample_share":0.7}'
        with self.assertRaises(RuntimeError):
            self.client.top("2026-12-01", "2026-12-02", 1)
        params = parse_qs(urlsplit(request.call_args.args[0].full_url).query)
        self.assertEqual(params["accuracy"], ["full"])
        self.assertIn("isRobot=='No'", params["filters"][0])

    def test_privacy(self):
        terms = ["+7 123", "a@domain.com", "123 456 7890", "мой адрес", "бренд сайт"]
        data = [row(name, 5) for name in terms] + [row("нечастая", 4)]
        self.assertEqual(_phrases(data), [["бренд сайт", 5]])

    def test_totals_and_hidden_rows(self):
        for total, daily in [(12, [12, 0]), (15, [])]:
            responses = [
                {"totals": [total, 11], "data": [row("2026-03-01", 12)]},
                {"totals": [100, 70], "data": []},
                {"totals": [9, 9], "data": []}, {"data": []},
            ]
            with patch.object(self.client, "_read", side_effect=responses) as read:
                report = self.client.report("brand", "2026-03-01", "2026-03-02")
                self.assertEqual(read.call_args_list[1].args[:2], ("2026-02-27", "2026-02-28"))
                self.assertEqual(report, dict(visits=total, users=11, organic=9,
                                              previous_visits=100, daily=daily, phrases=[]))

    def test_top(self):
        rows = [row("/ru/brands/" + name, count) for name, count in
                [("one", 10), ("two", 8), ("two/", 11), ("one/reviews", 80), ("..", 20)]]
        with patch.object(self.client, "_read", return_value={"data": rows, "total_rows": len(rows)}):
            self.assertEqual(self.client.top("2026-01-01", "2026-01-03", 2), ["two", "one"])


if __name__ == "__main__":
    unittest.main()
