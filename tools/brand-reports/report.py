"""Single-page Russian report. Only aggregate data; no remote assets."""
from datetime import date, timedelta
from html import escape
from pathlib import Path
import re
from string import Template

from metrika import SLUG, _phrases


def number(n):
    return f"{n:,}".replace(",", " ")


def span(a, b):
    return f'{a:%d.%m.%Y} — {b:%d.%m.%Y}'


def chart(data, first):
    if data["daily"]:
        totals = [sum(data["daily"][i:i+7]) for i in range(0, 28, 7)]
        labels = [f'{first+timedelta(days=i):%d.%m} – {first+timedelta(days=i+6):%d.%m}'
                  for i in range(0, 28, 7)]
        heading = "Визиты по неделям"
    else:
        totals = [data["organic"], data["visits"] - data["organic"]]
        labels = ["Поиск", "Остальные источники"]
        heading = "Источники визитов"
    html = f"<h2>{heading}</h2>"
    for label, value in zip(labels, totals):
        html += (f'<div class="bar"><div>{label}<b>{number(value)}</b></div>'
                 f'<div class="track"><div style="width:{100 * value / max(totals):.2f}%"></div></div></div>')
    if not data["daily"]:
        html += '<p class="note">Метрика скрыла часть разбивки по дням. Здесь показаны итоги за весь период.</p>'
    return html


def recommendation(terms, data):
    def matches(pattern):
        return sum(count for term, count in terms if re.search(pattern, term, re.I))

    site = matches(r"официал|сайт|каталог")
    about = matches(r"что за бренд|чей бренд|производ|стран[аыуе]")
    if site and about:
        return (f"По всем доступным фразам с 5 и более визитами запросы про сайт или каталог дали {number(site)} визитов, "
                f"а про бренд и происхождение — {number(about)}. "
                "Проверьте ссылку на каталог и добавьте короткий ответ о производителе. "
                "Обе группы запросов могут пересекаться.")
    if site:
        return (f"Доступные запросы про сайт или каталог дали {number(site)} визитов. "
                "Проверьте, можно ли с телефона сразу перейти из карточки к актуальной коллекции.")
    if about:
        return (f"Вопросы о бренде и производителе дали {number(about)} визитов по доступным фразам. "
                "Уточните в описании, где основан бренд и где выпускают его продукцию.")
    if not data["raw"]:
        return ("Проверьте, есть ли в карточке рабочая ссылка на сайт бренда. "
                "Если покупки доступны только на маркетплейсе, учитывайте переходы туда отдельно.")
    return ("Проверьте, куда ведёт ссылка на сайт с телефона. Для сверки с собственной аналитикой "
            "добавьте метку utm_source=wearbase и через 28 дней сравните переходы с визитами на вашем сайте.")


def document(data):
    start, end = (date.fromisoformat(data[key]) for key in ("start", "end"))
    if end - start != timedelta(days=27) or not re.fullmatch(SLUG, data["slug"]):
        raise ValueError("Ожидается карточка бренда и 28 дней")
    visits, previous = data["visits"], data["previous_visits"]
    values = [visits, previous, data["users"], data["organic"], data["filtered"], data["raw"], *data["daily"]]
    if (any(type(n) is not int or n < 0 for n in values) or not visits
            or max(data["users"], data["organic"]) > visits or data["filtered"] > data["raw"]
            or data["daily"] and (len(data["daily"]) != 28 or sum(data["daily"]) != visits)):
        raise ValueError("Несогласованные показатели карточки")
    terms = _phrases([{"dimensions": [{"name": term}], "metrics": [count]}
                      for term, count in data["phrases"]])
    rows = "".join(f'<div class="row"><span>{escape(term)}</span><b>{number(n)}</b></div>'
                   for term, n in terms[:5] if len(term) <= 44)
    if rows:
        rows += '<p class="note">Выборка доступных фраз с 5 и более визитами. Часть запросов поисковые системы скрывают.</p>'
    else:
        rows = ('<p class="empty">Нет доступных фраз для показа.</p>'
                '<p class="note">Показываем запросы с 5 и более визитами, если поисковая система передала текст фразы.</p>')
    delta = (f"{(visits - previous) * 100 / previous:+.1f} %".replace(".", ",").replace("-", "−")
             if previous else "нет базы")
    name = data["name"].strip()
    if len(name) > 58:
        raise ValueError("Длинное название требует ручной вёрстки")
    return Template(Path(__file__).with_name("page.html").read_text(encoding="utf-8")).substitute(
        name=escape(name), slug=data["slug"], period=span(start, end),
        size=54 if len(name) < 22 else (34 if len(name) < 35 else 20),
        comparison=span(start-timedelta(days=28), start-timedelta(days=1)),
        previous=number(previous), delta=delta, visits=number(visits), users=number(data["users"]),
        organic=number(data["organic"]), share=f'{100*data["organic"]/visits:.1f}'.replace(".", ","),
        chart=chart(data, start), phrases=rows, tip=recommendation(terms, data),
        filtered=number(data["filtered"]), raw=number(data["raw"]))
