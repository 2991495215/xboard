#!/usr/bin/env python3
import argparse
import gzip
import json
import os
import shlex
import subprocess
import sys
from datetime import datetime, time, timedelta
from pathlib import Path
from urllib.request import Request, urlopen
from zoneinfo import ZoneInfo

TZ = ZoneInfo('Asia/Shanghai')
S3_LOG = Path('/opt/edge-nginx/www/sites/sub.zinc/log/access.log')


def log_count(lines, day):
    # edge-nginx main logs in Beijing time, including masked subscription URLs.
    prefix = day.strftime('[%d/%b/%Y:')
    count = 0
    for line in lines:
        fields = line.split()
        if len(fields) < 8 or not fields[2].startswith(prefix) or fields[3] != '+0800]':
            continue
        path = fields[5]
        if path not in ('/ws', '/api/v1/guest/healthz') and not path.startswith(('/api/v1/server/', '/api/v2/server/')):
            count += 1
    return count


def s3_logs():
    paths = [S3_LOG, *sorted(S3_LOG.parent.glob('access.log.[0-9]*'))]
    for path in paths:
        opener = gzip.open if path.suffix == '.gz' else open
        with opener(path, 'rt', encoding='utf-8', errors='replace') as log:
            yield from log


def telegram(method, payload=None):
    url = 'https://api.telegram.org/bot' + os.environ['TELEGRAM_BOT_TOKEN'] + '/' + method
    data = json.dumps(payload).encode() if payload else None
    with urlopen(Request(url, data, {'Content-Type': 'application/json'}), timeout=15) as reply:
        result = json.load(reply)
    if not result.get('ok'):
        raise RuntimeError('Telegram rejected the request')
    return result['result']


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--preview', action='store_true')
    args = parser.parse_args()
    day = datetime.now(TZ).date() - timedelta(days=1)
    state = Path(os.environ.get('STATE_DIRECTORY', '/var/lib/zincnet-traffic-report')) / 'last-sent'
    if not args.preview and state.exists() and state.read_text().strip() == day.isoformat():
        print(f'{day}: already sent')
        return
    start = datetime.combine(day, time.min, TZ)
    end = start + timedelta(days=1)
    s3 = log_count(s3_logs(), day)
    # Count on s22 and propagate Docker errors instead of reporting zero.
    command = (f'docker logs --since {start.isoformat()} --until {end.isoformat()} '
               'zinc-s22-openresty 2>&1 | '
               """awk '$1=="zincnet" && ($2=="web" || $2=="subscription"){n++} END{print n+0}'""")
    s22 = int(subprocess.check_output([
        'ssh', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'ConnectTimeout=10', 's22',
        'bash -o pipefail -c ' + shlex.quote(command),
    ], timeout=90))
    note = '北京时间，统计网站和订阅请求，已排除健康探测和节点上报。'
    if day.isoformat() <= '2026-12-17':
        note = '北京时间，含切换前的健康探测，已排除节点上报。'
    message = f'ZINC NET 访问日报｜{day}\n\ns3：{s3:,} 次\ns22：{s22:,} 次\n合计：{s3 + s22:,} 次\n\n{note}'
    if args.preview:
        print(message)
        return
    if telegram('getMe')['username'].lower() != 'zane_trent_bot':
        raise RuntimeError('Telegram bot does not match @Zane_trent_bot')
    chat_id = os.environ['TELEGRAM_CHAT_ID']
    if telegram('getChat', {'chat_id': chat_id})['type'] != 'private':
        raise RuntimeError('Telegram target is not a private chat')
    sent = telegram('sendMessage', {'chat_id': chat_id, 'text': message})
    pending = state.with_suffix('.pending')
    pending.write_text(day.isoformat() + '\n')
    pending.replace(state)
    print(f'{day}: s3={s3}, s22={s22}, Telegram message_id={sent["message_id"]}')


if __name__ == '__main__':
    try:
        main()
    except Exception as exc:
        # Network exceptions can include the Telegram token in their URL.
        sys.exit(f'ZINC NET report failed: {type(exc).__name__}' + (f': {exc}' if type(exc) is RuntimeError else ''))
