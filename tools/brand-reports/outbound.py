"""One read-only query for the whole batch. No raw referrers or identifiers leave the server."""
import re
import shlex
import subprocess
from datetime import date, timedelta


def fetch(slugs, start, end):
    if not slugs or any(not re.fullmatch(r"[a-z0-9][a-z0-9_-]{0,119}", s) for s in slugs):
        raise ValueError("Некорректный идентификатор бренда")
    first = date.fromisoformat(start)
    after = date.fromisoformat(end) + timedelta(days=1)
    ids = ", ".join(f"'{s}'" for s in slugs)
    period = f"created_at >= '{first}' AND created_at < '{after}'"
    sql = f"""
    SELECT CONCAT('WB|',b.slug,'|',HEX(b.title),'|',COUNT(c.id),'|',
      SUM(CASE WHEN c.ua_hash IS NOT NULL AND noisy.ua_hash IS NULL
        AND TRIM(TRAILING '/' FROM SUBSTRING_INDEX(SUBSTRING_INDEX(c.referer,'?',1),'#',1))
           = CONCAT('https://wearbase.ru/ru/brands/',b.slug) THEN 1 ELSE 0 END),
      '|',COALESCE(b.origin_status,'unchecked'),'|END') AS report
    FROM brand b
    LEFT JOIN brand_outbound_click c ON c.brand_id=b.id AND c.link_type='website'
      AND c.created_at >= '{first}' AND c.created_at < '{after}'
    LEFT JOIN (SELECT ua_hash FROM brand_outbound_click WHERE {period}
               GROUP BY ua_hash HAVING COUNT(DISTINCT brand_id)>=500) noisy
      ON noisy.ua_hash=c.ua_hash
    WHERE b.slug IN ({ids}) AND b.status='active' AND b.closed_at IS NULL
      AND b.merged_into_id IS NULL
    GROUP BY b.id,b.slug,b.title,b.origin_status
    """
    command = "cd wearbase.ru && php bin/console dbal:run-sql --no-ansi --force-fetch " + shlex.quote(sql.strip())
    raw = subprocess.run(["ssh", "-oBatchMode=yes", "-oConnectTimeout=12", "regru", command],
                         timeout=55, capture_output=True, text=True)
    if raw.returncode:
        raise RuntimeError("Не получены данные /go/. Проверьте доступ ssh regru и схему Wearbase.")
    rows = {}
    for slug, title, all_hits, matched, origin in re.findall(
            r"WB\|([a-z0-9_-]+)\|([A-F0-9]+)\|(\d+)\|(\d+)\|(\w+)\|END", raw.stdout):
        rows[slug] = dict(name=bytes.fromhex(title).decode(), raw=int(all_hits),
                          filtered=int(matched), origin=origin)
    if not rows:
        raise RuntimeError("Не найдены активные бренды или изменился формат ответа БД")
    return rows
