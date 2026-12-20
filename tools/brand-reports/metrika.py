"""Read-only, aggregate Yandex Metrika reports for Wearbase entry pages."""
import json
import os
import re
import shlex
import time
from collections import Counter
from datetime import date, timedelta
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import Request, urlopen

SLUG = r"[a-z0-9][a-z0-9_-]*"
ENTRY = "^https://wearbase[.]ru/ru/brands/{}/?([?].*)?$"
ORG = " AND ym:s:lastTrafficSource=='organic'"


def _token(env_file):
    value = os.environ.get("YANDEX_METRIKA_TOKEN", "").strip()
    if not value and env_file:
        for line in Path(env_file).read_text(encoding="utf-8").splitlines():
            match = re.match(r"^\s*(?:export\s+)?YANDEX_METRIKA_TOKEN\s*=(.*)", line)
            if match:
                words = shlex.split(match[1], comments=True)
                if len(words) == 1:
                    value = words[0].strip()
    if not value:
        raise ValueError("Задайте YANDEX_METRIKA_TOKEN в окружении или в файле настроек")
    return value


def _period(start, end):
    first, last = date.fromisoformat(start), date.fromisoformat(end)
    days = (last - first).days + 1
    if days < 1:
        raise ValueError("Дата окончания раньше начала периода")
    return first, days


def _phrases(rows):
    phrases = []
    for row in rows:
        term = (row["dimensions"][0]["name"] or "").strip()
        count = int(row["metrics"][0])
        if count < 5 or not re.fullmatch(r"[a-zA-Zа-яА-ЯёЁ0-9 -]{2,90}", term):
            continue
        if len(re.findall(r"\d", term)) >= 5 or re.search(
            r"\b(телефон|тел|адрес|контакт|почта|email|telegram|паспорт|инн)\b", term, re.I
        ):
            continue
        phrases.append([term, count])
    return phrases


class Metrika:
    def __init__(self, env_file: str | None, counter: str):
        self._token = _token(env_file)
        self._counter = counter

    def _read(self, start, end, pattern, dimension, extra=""):
        params = dict(
            ids=self._counter, accuracy="full", date1=start, date2=end,
            metrics="ym:s:visits,ym:s:users", dimensions="ym:s:" + dimension,
            filters="ym:s:isRobot=='No' AND ym:s:startURL=~'" + ENTRY.format(pattern) + "'" + extra,
            sort="-ym:s:visits", limit=100000,
        )
        request = Request("https://api-metrika.yandex.net/stat/v1/data?" + urlencode(params),
                          headers={"Authorization": "OAuth " + self._token})
        for attempt in range(3):
            try:
                with urlopen(request, timeout=30) as resp:
                    result = json.load(resp)
                break
            except (URLError, TimeoutError) as exc:
                status = exc.code if isinstance(exc, HTTPError) else 0
                if attempt == 2 or (status and status < 500 and status != 429):
                    raise RuntimeError(f"Метрика недоступна ({status or 'сеть'}, {dimension})") from None
                time.sleep(2 ** attempt)
        if result.get("sample_share") != 1 or result.get("sampled"):
            raise RuntimeError("Метрика не вернула полную выборку")
        return result

    def top(self, start: str, end: str, limit: int) -> list[str]:
        """Rank only rows visible in Metrika, merging optional trailing slashes."""
        _period(start, end)
        if limit < 1:
            raise ValueError("Лимит должен быть положительным")
        result = self._read(start, end, SLUG, "startURLPath")
        if result["total_rows"] > len(result["data"]):
            raise RuntimeError("Метрика вернула неполный список страниц. Сократите период")
        counts = Counter()
        for row in result["data"]:
            match = re.fullmatch(r"/ru/brands/(" + SLUG + r")/?", row["dimensions"][0]["name"] or "")
            if match:
                counts[match[1]] += int(row["metrics"][0])
        return sorted(counts, key=lambda key: (-counts[key], key))[:limit]

    def report(self, slug: str, start: str, end: str) -> dict:
        if not re.fullmatch(SLUG, slug):
            raise ValueError("Недопустимый slug бренда")
        first, days = _period(start, end)
        current = self._read(start, end, slug, "date")
        previous = self._read((first - timedelta(days=days)).isoformat(),
                              (first - timedelta(days=1)).isoformat(), slug, "date")
        search = self._read(start, end, slug, "lastTrafficSource", ORG)
        queries = self._read(start, end, slug, "lastSearchPhrase", ORG)
        # Metrika may suppress small groups even with accuracy=full. Never sum
        # displayed rows for totals or invent zeroes for withheld daily traffic.
        visits, users = map(int, current["totals"])
        by_day = {row["dimensions"][0]["name"]: int(row["metrics"][0]) for row in current["data"]}
        daily = [by_day.get((first + timedelta(days=i)).isoformat(), 0) for i in range(days)]
        return {
            "visits": visits, "users": users, "organic": int(search["totals"][0]),
            "previous_visits": int(previous["totals"][0]),
            "daily": daily if sum(daily) == visits else [],
            "phrases": _phrases(queries["data"]),
        }
