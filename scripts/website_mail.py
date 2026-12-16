"""IMAP/SMTP adapter for one approved sales mailbox. All I/O stays on pipes."""
import email.policy
import imaplib
import json
import re
import smtplib
import ssl
import sys
from email.message import EmailMessage
from email.parser import BytesParser
from email.utils import formatdate, getaddresses, make_msgid, parsedate_to_datetime
from html.parser import HTMLParser

ADDRESS = 'sales@en.xygmb.com'
LIMIT = 768 * 1024


class PlainText(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []
        self.hidden = 0

    def handle_starttag(self, tag, attrs):
        if tag in {'script', 'style', 'head'}:
            self.hidden += 1
        elif tag in {'p', 'br', 'div', 'tr', 'li'}:
            self.parts.append('\n')

    def handle_endtag(self, tag):
        if tag in {'script', 'style', 'head'}:
            self.hidden = max(0, self.hidden - 1)

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)


def clean(value, limit):
    return str(value or '').replace('\x00', '').strip()[:limit]


def parse_item(raw, uid, size):
    item = BytesParser(policy=email.policy.default).parsebytes(raw)
    senders = getaddresses(item.get_all('From', []))
    name, address = senders[0] if len(senders) == 1 else ('', '')
    names = [clean(p.get_filename(), 160) for p in item.walk() if p.get_filename()][:40]
    part = item.get_body(preferencelist=('plain', 'html'))
    text = ''
    if part:
        try:
            text = part.get_content()
        except (LookupError, ValueError):
            text = (part.get_payload(decode=True) or b'').decode('utf-8', 'replace')
        if part.get_content_type() == 'text/html':
            reader = PlainText()
            reader.feed(text)
            text = ''.join(reader.parts)
    truncated = size > len(raw) or len(text) > 18000
    text = clean(text, 18000) or '此邮件无可预览的正文，请在飞书邮箱查看原件。'
    if truncated:
        text += '\n\n[长邮件仅显示部分内容，附件和完整邮件请在飞书查看。]'
    try:
        date = parsedate_to_datetime(str(item['Date'])).isoformat()
    except (ValueError, TypeError, OverflowError):
        date = None
    return {'uid': uid, 'name': clean(name, 120), 'email': clean(address, 254),
            'subject': clean(item['Subject'], 320) or '无主题', 'message': text,
            'date': date, 'attachments': names, 'message_id': clean(item['Message-ID'], 240)}


def checked(response):
    if response[0] != 'OK':
        raise ValueError('mailbox error')
    return response[1]


def receive(data, context, verify_only=False):
    with imaplib.IMAP4_SSL('imap.feishu.cn', 993, ssl_context=context, timeout=10) as server:
        checked(server.login(ADDRESS, data['password']))
        checked(server.select('INBOX', readonly=True))
        epoch = str(int(server.response('UIDVALIDITY')[1][0]))
        if verify_only:
            return {'ok': True}
        last = int(data.get('cursor', 0)) if data.get('epoch') == epoch else 0
        ids = checked(server.uid('SEARCH', None, 'UID', str(last + 1) + ':*'))[0].split()
        batch = sorted({int(i) for i in ids if int(i) > last})[:12]
        records = []
        for uid in batch:
            parts = checked(server.uid('FETCH', str(uid), '(RFC822.SIZE BODY.PEEK[]<0.%d>)' % LIMIT))
            pair = next((p for p in parts if isinstance(p, tuple)), None)
            if not pair:
                raise ValueError('incomplete fetch')
            length = re.search(rb'RFC822.SIZE (\d+)', pair[0])
            size = int(length.group(1)) if length else LIMIT + 1
            try:
                records.append(parse_item(pair[1], uid, size))
            except (ValueError, LookupError, TypeError, UnicodeError, RecursionError, IndexError, AttributeError):
                records.append({'uid': uid, 'email': '', 'name': '', 'subject': '邮件格式无法解析',
                                'message': '请在飞书邮箱查看原始来信。', 'attachments': []})
        return {'ok': True, 'epoch': epoch, 'messages': records}


def transmit(data, context, verify_only=False):
    with smtplib.SMTP_SSL('smtp.feishu.cn', 465, context=context, timeout=10) as server:
        server.login(ADDRESS, data['password'])
        if verify_only:
            return {'ok': True}
        msg = EmailMessage()
        msg['From'] = ADDRESS
        msg['To'] = data['to']
        msg['Subject'] = data['subject']
        msg['Date'] = formatdate(localtime=False)
        msg['Message-ID'] = make_msgid(domain='en.xygmb.com')
        if re.fullmatch(r'<[!-;=?-~]{1,230}>', data.get('reply_to') or ''):
            msg['In-Reply-To'] = data['reply_to']
            msg['References'] = data['reply_to']
        msg.set_content(data['message'])
        server.send_message(msg, from_addr=ADDRESS, to_addrs=[data['to']])
    return {'ok': True}


def main(data):
    context = ssl.create_default_context()
    if data['action'] == 'check':
        receive(data, context, True)
        return transmit(data, context, True)
    if data['action'] == 'receive':
        return receive(data, context)
    if data['action'] == 'send':
        return transmit(data, context)
    raise ValueError('unsupported operation')


if __name__ == '__main__':
    try:
        print(json.dumps(main(json.load(sys.stdin)), ensure_ascii=True))
    except Exception:
        print('{"ok":false}')
        sys.exit(1)
