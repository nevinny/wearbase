"""Local reports only. Never sends messages or uploads analytics."""
import argparse
import csv
import json
import os
import subprocess
import sys
from datetime import date, datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

from metrika import Metrika
from outbound import fetch

HERE = Path(__file__).resolve().parent
ROOT = HERE.parents[1]


def collect(args, start, end, directory):
    api = Metrika(args.env_file, args.counter)
    slugs = list(dict.fromkeys(args.brands or api.top(start, end, args.top)))
    if not slugs:
        raise ValueError("Нет видимых карточек за период")
    brands = fetch(slugs, start, end)
    failures = []
    for slug in slugs:
        brand = brands.get(slug)
        if not brand or brand["origin"] in {"foreign", "unknown"}:
            print(f"{slug}: пропуск, проверьте статус или происхождение", file=sys.stderr)
            continue
        try:
            data = api.report(slug, start, end)
            if not data["visits"]:
                print(f"{slug}: нет данных для отчёта", file=sys.stderr)
                continue
            record = dict(start=start, end=end, slug=slug, **brand, **data)
            (directory / f"{slug}.json").write_text(
                json.dumps(record, ensure_ascii=False, indent=2), encoding="utf-8")
            print(f'{slug}: {data["visits"]} визитов', flush=True)
        except (RuntimeError, ValueError, KeyError, OSError) as exc:
            failures.append(slug)
            print(f"{slug}: {exc}", file=sys.stderr)
    if failures:
        print("Не получены данные: " + ", ".join(failures), file=sys.stderr)
    return bool(failures)


def render(directory):
    from report import document
    items = []
    for src in sorted(directory.glob("*.json")):
        data = json.loads(src.read_text(encoding="utf-8"))
        html = document(data)
        if src.stem != data["slug"]:
            raise ValueError("Имя файла должно совпадать с идентификатором карточки")
        src.with_suffix(".html").write_text(html, encoding="utf-8")
        items.append(data)
    if not items:
        raise ValueError("Нет данных для создания отчётов")
    subprocess.run(["node", str(HERE / "print.cjs"), str(directory)],
                   input=json.dumps([d["slug"] for d in items]), text=True, check=True)
    with (directory / "index.csv").open("w", newline="", encoding="utf-8-sig") as f:
        writer = csv.writer(f, delimiter=";")
        writer.writerow(["Карточка", "Начало", "Конец", "Посетители", "Визиты", "Из поиска",
                         "Визиты ранее", "События /go/ на сайты", "После фильтра", "Происхождение", "PDF"])
        for d in sorted(items, key=lambda row: -row["visits"]):
            writer.writerow(["https://wearbase.ru/ru/brands/"+d["slug"], d["start"], d["end"], d["users"],
                             d["visits"], d["organic"], d["previous_visits"], d["raw"], d["filtered"],
                             d["origin"], d["slug"]+".pdf"])
    print(f"Отчётов: {len(items)}. {directory}")


def main():
    os.umask(0o077)
    today = datetime.now(ZoneInfo("Europe/Moscow")).date()
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--publication-preview", action="store_true",
                      help="Сверить сроки и данные запрошенных отчётов в текущем окружении без отправки")
    mode.add_argument("--brands", nargs="+", metavar="SLUG")
    mode.add_argument("--top", type=int, choices=range(1, 101), metavar="1..100")
    mode.add_argument("--rebuild", type=Path, help="Пересобрать сохранённый пакет JSON без сети")
    parser.add_argument("--end", type=date.fromisoformat, default=today-timedelta(days=2))
    parser.add_argument("--env-file", default=str(ROOT / ".env.local"))
    parser.add_argument("--counter", default="105219484")
    parser.add_argument("--out", type=Path, default=Path.home() / "Downloads" / "Wearbase-Reports")
    args = parser.parse_args()
    if args.publication_preview:
        return subprocess.run(["php", "bin/console", "app:brand:publication-reports", "--dry-run"],
                              cwd=ROOT, check=False).returncode
    if args.rebuild:
        render(args.rebuild.resolve(strict=True))
        return 0
    if args.end >= today:
        parser.error("Допустимы только полные дни до сегодняшнего по Москве")
    start, end = (args.end-timedelta(days=27)).isoformat(), args.end.isoformat()
    folder = args.out.resolve() / (end + "_" + datetime.now().strftime("%Y%m%d-%H%M%S-%f"))
    if folder.is_relative_to(ROOT) and not folder.is_relative_to(ROOT / "var"):
        parser.error("Сохраняйте приватные отчёты вне репозитория или в var/")
    folder.mkdir(mode=0o700, parents=True, exist_ok=False)
    print(folder, flush=True)
    partial = collect(args, start, end, folder)
    render(folder)
    return 1 if partial else 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (ValueError, OSError, RuntimeError, subprocess.SubprocessError) as err:
        sys.exit(f"Ошибка: {err}")
