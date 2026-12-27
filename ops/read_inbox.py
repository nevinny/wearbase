"""Decode one Maildir message locally. No network or attachment extraction."""
import json
import re
import sys
from email import policy
from email.parser import BytesParser
from email.utils import parseaddr
from html.parser import HTMLParser


class TextOnly(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []

    def handle_data(self, text):
        self.parts.append(text.strip())


def decode(message, mailbox):
    def header(key):
        return ' '.join(str(message.get(key, '')).split())

    sender = parseaddr(header('From'))[1]
    local = sender.lower().partition('@')[0]
    if (not sender or sender.lower() == mailbox.lower() or local in ('mailer-daemon', 'postmaster')
            or header('Return-Path') == '<>' or header('Auto-Submitted').lower() not in ('', 'no')
            or message.get_content_type() == 'multipart/report'):
        return {'skip': True}

    bulk = (header('Precedence').lower() in ('bulk', 'list', 'junk')
            or 'List-Id' in message or 'List-Unsubscribe' in message
            or re.fullmatch(r'(?:do[._-]?not[._-]?reply|no[._-]?reply)(?:\+.*)?', local))
    body = message.get_body(preferencelist=('plain', 'html'))
    text = ''
    if body is not None:
        try:
            text = body.get_content()
        except (UnicodeError, LookupError):
            text = (body.get_payload(decode=True) or b'').decode('utf-8', 'replace')
        if body.get_content_type() == 'text/html':
            parser = TextOnly()
            parser.feed(text)
            text = '\n'.join(filter(None, parser.parts))
    return {'skip': False, 'alert': not bulk, 'sender': sender, 'from': header('From')[:250],
            'subject': header('Subject')[:180] or '(без темы)', 'date': header('Date')[:100],
            'text': text.strip()[:60000] or '[Проверьте оригинал письма в веб-почте]'}


with open(sys.argv[1], 'rb') as source:
    mail = BytesParser(policy=policy.default).parse(source)
print(json.dumps(decode(mail, sys.argv[2])))
