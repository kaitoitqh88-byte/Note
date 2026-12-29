#!/usr/bin/env python3
"""Site Attack Blocker - tien trinh tu dong chay tren VPS moi phut (cron /etc/cron.d/site-blocker).

Moi lan chay, voi tung website:
  1. Go chan cac IP het han (muc co ghi chu bat dau bang "exp=<epoch>").
  2. Neu website bat tu dong: doc log IP that trong cua so vua qua, IP nao vuot nguong thi chan tam thoi.
     IP het han nhung van tan cong thi duoc chan tiep mot chu ky nua.
Chi reload nginx mot lan khi co thay doi; `nginx -t` loi thi khoi phuc danh sach cu.
Muc chan khong co "exp=" la chan vinh vien, tien trinh nay khong bao gio dung den.

File nay do site_attack_blocker.php cai dat, khong sua tay tren VPS. Tuong thich Python 3.6+.
"""
import argparse
import calendar
import glob
import ipaddress
import json
import os
import re
import subprocess
import sys
import time

try:
    import fcntl
except ImportError:  # Windows, chi dung khi chay test
    fcntl = None

DATA_DIR = '/www/server/panel/vhost/nginx/site-blocker'
VHOST_DIR = '/www/server/panel/vhost/nginx'
LOG_DIR = '/www/wwwlogs/site-blocker'
LOCK_FILE = '/run/site-blocker.lock'
HOOK_MARK = '# site-blocker-hook'
MAX_READ_BYTES = 32 * 1024 * 1024
MAX_NEW_PER_SITE = 200
MAX_ENTRIES = 20000
MAX_BOT_CHECKS = 10
BOT_CACHE_SECONDS = 86400

LINE_RE = re.compile(r'^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) \S+(?: "[^"]*" "([^"]*)")?')
LIST_RE = re.compile(r'^\s*([0-9A-Fa-f:./]+)\s+1;\s*(?:#\s*(.*))?$')
EXP_RE = re.compile(r'^exp=(\d{10})(?:\s|$)')
BOT_UA_RE = re.compile(r'googlebot|google-inspectiontool|adsbot-google|mediapartners-google|bingbot|yandex|baiduspider|applebot|coccocbot', re.I)
BOT_HOST_RE = re.compile(r'\.(?:googlebot\.com|google\.com|search\.msn\.com|yandex\.(?:com|ru|net)|crawl\.baidu\.(?:com|jp)|applebot\.apple\.com|coccoc\.com)$', re.I)
# File tinh tai thanh cong: mo mot trang nhieu anh (vd. UX Builder) de vuot 120 request/phut nen khong tinh vao flood.
# Giu giong SiteAttackBlocker::STATIC_PATH.
STATIC_RE = re.compile(r'^(?![^?]*\.php)[^?]*\.(?:css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3)(?:\?|$)', re.I)
STATIC_STATUS = (200, 206, 304)
MONTHS = dict((m, i + 1) for i, m in enumerate('Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec'.split()))


def load_json(path):
    try:
        with open(path, encoding='utf-8') as handle:
            data = json.load(handle)
        return data if isinstance(data, dict) else {}
    except (OSError, ValueError):
        return {}


def write_atomic(path, text):
    tmp = path + '.agenttmp'
    with open(tmp, 'w', encoding='utf-8', newline='\n') as handle:
        handle.write(text)
    os.chmod(tmp, 0o644)
    os.replace(tmp, path)


def parse_list(text):
    entries = {}
    for line in text.split('\n'):
        match = LIST_RE.match(line.rstrip('\r'))
        if match:
            entries[match.group(1)] = (match.group(2) or '').strip()
    return entries


def build_list(entries):
    lines = ['# Danh sach chan cua Site Attack Blocker (moi dong: IP hoac CIDR, gia tri 1, ghi chu)']
    for entry in sorted(entries):
        note = entries[entry]
        lines.append(entry + ' 1;' + (' # ' + note if note else ''))
    return '\n'.join(lines) + '\n'


def expiry(note):
    match = EXP_RE.match(note)
    return int(match.group(1)) if match else None


def networks(ranges):
    result = []
    for item in ranges:
        try:
            result.append(ipaddress.ip_network(item, strict=False))
        except ValueError:
            continue
    return result


def in_networks(address, nets):
    return any(address.version == net.version and address in net for net in nets)


def parse_time(value, cache):
    """'28/Dec/2026:15:24:01 +0700' -> epoch; phan ngay/gio/phut duoc cache vi lap lai rat nhieu."""
    key = value[:18] + value[20:]
    base = cache.get(key)
    if base is None:
        try:
            stamp = (int(value[7:11]), MONTHS[value[3:6]], int(value[0:2]), int(value[12:14]), int(value[15:17]), 0)
            zone = value[21:26]
            offset = (int(zone[1:3]) * 3600 + int(zone[3:5]) * 60) * (-1 if zone[0] == '-' else 1)
            base = calendar.timegm(stamp) - offset
        except (ValueError, KeyError, IndexError):
            return None
        cache[key] = base
    try:
        return base + int(value[18:20])
    except ValueError:
        return None


def read_window(path, start, max_bytes=MAX_READ_BYTES):
    """Doc nguoc tu cuoi log den moc start. Tra ve (cac dong da tach, True neu log qua lon nen chi doc duoc mot phan)."""
    rows = []
    try:
        if os.path.getmtime(path) < start:
            return rows, False
        with open(path, 'rb') as handle:
            size = handle.seek(0, os.SEEK_END)
            offset = max(0, size - max_bytes)
            handle.seek(offset)
            lines = handle.read(max_bytes).decode('utf-8', 'replace').split('\n')
    except OSError:
        return rows, False
    if offset > 0:
        lines = lines[1:]
    cache = {}
    for line in reversed(lines):
        match = LINE_RE.match(line)
        if not match:
            continue
        stamp = parse_time(match.group(2), cache)
        if stamp is None:
            continue
        if stamp < start:
            # Dong log duoc ghi khi request ket thuc nen thu tu gan nhu tuyet doi; cho lech 1 phut.
            if stamp < start - 60:
                return rows, False
            continue
        rows.append((match.group(1), stamp, match.group(3).upper(), match.group(4), int(match.group(5)), match.group(6) or ''))
    return rows, offset > 0


def is_static_hit(method, path, status):
    return method in ('GET', 'HEAD') and status in STATIC_STATUS and STATIC_RE.search(path) is not None


def collect_stats(rows, since, brute_re, scan_re):
    stats = {}
    for ip, stamp, method, path, status, agent in rows:
        if stamp <= since.get(ip, 0):
            continue
        item = stats.get(ip)
        if item is None:
            item = stats[ip] = {'brute': 0, 'scan': 0, 'not_found': 0, 'peak_per_minute': 0, 'minutes': {}, 'bot': False}
        if method == 'POST' and brute_re.search(path):
            item['brute'] += 1
        if scan_re.search(path):
            item['scan'] += 1
        if status == 404:
            item['not_found'] += 1
        if not is_static_hit(method, path, status):
            minute = stamp // 60
            count = item['minutes'].get(minute, 0) + 1
            item['minutes'][minute] = count
            if count > item['peak_per_minute']:
                item['peak_per_minute'] = count
        if not item['bot'] and BOT_UA_RE.search(agent):
            item['bot'] = True
    return stats


def reasons_for(item, thresholds):
    labels = (
        ('brute', 'Dò mật khẩu WordPress (%d)'),
        ('scan', 'Quét file nhạy cảm (%d)'),
        ('peak_per_minute', 'Flood %d req/phút'),
        ('not_found', 'Nhiều 404 (%d)'),
    )
    result = []
    for key, label in labels:
        limit = int(thresholds.get(key, 0))
        if limit > 0 and item[key] >= limit:
            result.append(label % item[key])
    return result


def getent(database, name):
    """Tra DNS co gioi han thoi gian. None = khong tra loi, '' = khong co ban ghi."""
    try:
        done = subprocess.run(['getent', database, name], stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=3)
        return done.stdout.decode('utf-8', 'replace')
    except (OSError, subprocess.SubprocessError):
        return None


class BotVerifier(object):
    """Xac minh IP tu xung la bot tim kiem bang DNS nguoc roi DNS xuoi, de khong chan nham Googlebot/Bingbot."""

    def __init__(self, cache, now, lookup=getent):
        self.now = now
        self.lookup = lookup
        self.cache = dict((ip, stamp) for ip, stamp in cache.items() if now - stamp < BOT_CACHE_SECONDS)
        self.checks = 0
        self.resolver_ok = None

    def must_skip(self, ip):
        """True neu la bot that, hoac chua xac minh duoc (khi do khong chan, de lan chay sau)."""
        if ip in self.cache:
            return True
        if self.checks >= MAX_BOT_CHECKS:
            return True
        self.checks += 1
        answer = self.lookup('hosts', ip)
        if answer is None:
            return True
        if answer == '':
            if self.resolver_ok is None:
                self.resolver_ok = bool(self.lookup('hosts', '8.8.8.8'))
            return not self.resolver_ok
        hosts = [name for name in answer.split()[1:] if BOT_HOST_RE.search(name)]
        for host in hosts:
            forward = self.lookup('ahosts', host)
            if forward is None:
                return True
            if ip in [line.split()[0] for line in forward.split('\n') if line.strip()]:
                self.cache[ip] = self.now
                return True
        return False


def process_site(site, paths, shared, now, lookup=getent):
    """Tinh thay doi cho mot website, chua ghi gi. Tra ve dict ket qua."""
    try:
        with open(paths['list'], encoding='utf-8', errors='replace') as handle:
            old_text = handle.read()
    except OSError:
        old_text = ''
    entries = parse_list(old_text)
    config = load_json(paths['auto'])
    state = load_json(paths['state'])
    enabled = config.get('enabled') is True
    since = dict((ip, int(stamp)) for ip, stamp in state.get('since', {}).items())
    events = []

    # Muc nguoi dung vua go tren trang web: khong tinh lai cac dong log cu cua IP do.
    for ip in state.get('active', []):
        if ip not in entries:
            since[ip] = max(since.get(ip, 0), now)

    # Muc tam thoi nguoi dung vua them tay: chi tinh cac dong log sau luc them.
    known = set(state.get('active', []))
    for ip, note in entries.items():
        if ip not in known and expiry(note) is not None:
            since[ip] = max(since.get(ip, 0), now)

    original = set(entries)
    expired = {}
    for ip in list(entries):
        until = expiry(entries[ip])
        if until is not None and until <= now:
            expired[ip] = entries.pop(ip)

    error = ''
    truncated = False
    seen = 0
    verifier = BotVerifier(state.get('bots', {}), now, lookup)
    if enabled:
        try:
            with open(paths['vhost'], encoding='utf-8', errors='replace') as handle:
                hooked = HOOK_MARK in handle.read()
        except OSError:
            hooked = False
        if not hooked:
            error = 'Vhost đã mất hook nên không có log IP thật; hãy lưu lại cấu hình tự động trên trang công cụ.'
        window = max(1, int(config.get('window_minutes', 10))) * 60
        block_seconds = max(1, int(config.get('block_minutes', 60))) * 60
        rows, truncated = read_window(paths['log'], now - window)
        seen = len(rows)
        stats = collect_stats(rows, since, shared['brute_re'], shared['scan_re'])
        protected = shared['cloudflare'] + networks(config.get('protect', []))
        listed_nets = networks([entry for entry in entries if '/' in entry])
        thresholds = config.get('thresholds', {})
        candidates = []
        for ip, item in stats.items():
            if ip in entries:
                continue
            reasons = reasons_for(item, thresholds)
            if reasons:
                score = item['brute'] * 5 + item['scan'] * 5 + item['peak_per_minute'] + item['not_found']
                candidates.append((score, ip, reasons, item['bot']))
        candidates.sort(key=lambda row: (-row[0], row[1]))
        added = 0
        for _, ip, reasons, claims_bot in candidates:
            if added >= MAX_NEW_PER_SITE or len(entries) >= MAX_ENTRIES:
                error = 'Quá nhiều IP tấn công cùng lúc, phần còn lại sẽ được xử lý ở phút sau.'
                break
            try:
                address = ipaddress.ip_address(ip)
            except ValueError:
                continue
            if not address.is_global or in_networks(address, protected) or in_networks(address, listed_nets):
                continue
            if claims_bot and verifier.must_skip(ip):
                continue
            reason = ', '.join(reasons)
            entries[ip] = 'exp=%d auto %s %s' % (now + block_seconds, time.strftime('%Y-%m-%d %H:%M', time.localtime(now)), reason)
            since[ip] = now
            added += 1
            events.append(('gia-han' if ip in expired else 'chan', ip, reason))
        since_floor = now - window
    else:
        since_floor = now

    for ip in expired:
        if ip not in entries:
            since[ip] = now
            events.append(('go', ip, 'hết hạn'))

    return {
        'site': site,
        'paths': paths,
        'old_text': old_text,
        'changed': bool(events),
        # Gia han chi doi ghi chu, tap IP bi chan giu nguyen nen khong can reload nginx.
        'reload': set(entries) != original,
        'entries': entries,
        'events': events,
        'state': {
            'last_run': now,
            'lines': seen,
            'truncated': truncated,
            'error': error,
            'since': dict((ip, stamp) for ip, stamp in since.items() if stamp > since_floor or ip in entries),
            'active': sorted(entries) if enabled else [],
            'bots': verifier.cache,
        },
        'old_state': state,
    }


def nginx_reload(nginx):
    """Tra ve chuoi rong neu thanh cong, nguoc lai la thong bao loi."""
    if nginx == 'none':
        return ''
    try:
        for arguments in (['-t'], ['-s', 'reload']):
            done = subprocess.run([nginx] + arguments, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, timeout=50)
            if done.returncode != 0:
                tail = done.stdout.decode('utf-8', 'replace').strip().split('\n')[-3:]
                return 'nginx ' + ' '.join(arguments) + ' lỗi: ' + ' | '.join(tail)
    except (OSError, subprocess.SubprocessError) as exception:
        return 'Không chạy được nginx: ' + str(exception)
    return ''


def find_nginx():
    for path in ('/www/server/nginx/sbin/nginx', '/usr/sbin/nginx', '/usr/bin/nginx', '/usr/local/sbin/nginx'):
        if os.access(path, os.X_OK):
            return path
    return 'nginx'


def acquire_lock(path):
    if fcntl is None:
        return True
    handle = open(path, 'w')
    for _ in range(20):
        try:
            fcntl.flock(handle, fcntl.LOCK_EX | fcntl.LOCK_NB)
            return handle
        except OSError:
            time.sleep(1)
    return None


def run(root='', now=None, nginx=None):
    now = int(time.time()) if now is None else now
    data_dir = root + DATA_DIR
    shared = load_json(data_dir + '/agent.json')
    if not shared:
        sys.stderr.write('Thieu agent.json\n')
        return 1
    lock = acquire_lock(root + LOCK_FILE)
    if lock is None:
        return 0
    rules = {
        'brute_re': re.compile(shared['brute_re'], re.I),
        'scan_re': re.compile(shared['scan_re'], re.I),
        'cloudflare': networks(shared['cloudflare']),
    }

    results = []
    for list_path in sorted(glob.glob(data_dir + '/*.list')):
        site = os.path.basename(list_path)[:-5]
        paths = {
            'list': list_path,
            'auto': data_dir + '/' + site + '.auto.json',
            'state': data_dir + '/' + site + '.state.json',
            'vhost': root + VHOST_DIR + '/' + site + '.conf',
            'log': root + LOG_DIR + '/' + site + '.log',
        }
        try:
            results.append(process_site(site, paths, rules, now))
        except Exception as exception:  # mot website loi khong duoc lam dung cac website khac
            sys.stderr.write('%s: %s\n' % (site, exception))

    changed = [result for result in results if result['changed']]
    failure = ''
    if changed:
        try:
            for result in changed:
                write_atomic(result['paths']['list'], build_list(result['entries']))
            if any(result['reload'] for result in changed):
                failure = nginx_reload(nginx or find_nginx())
        except OSError as exception:
            failure = 'Không ghi được danh sách chặn: ' + str(exception)
        if failure:
            for result in changed:
                write_atomic(result['paths']['list'], result['old_text'])

    history = []
    for result in results:
        state = result['state']
        if failure and result['changed']:
            # Chua ap dung duoc: giu trang thai cu de phut sau tinh lai tu dau.
            state = dict(result['old_state'], last_run=now, error=failure)
        elif result['changed']:
            for kind, ip, reason in result['events']:
                history.append('\t'.join([time.strftime('%Y-%m-%d %H:%M:%S', time.localtime(now)), result['site'], kind, ip, reason]))
        write_atomic(result['paths']['state'], json.dumps(state, ensure_ascii=False))
    if history:
        with open(root + LOG_DIR + '/_auto.log', 'a', encoding='utf-8', newline='\n') as handle:
            handle.write('\n'.join(history) + '\n')
    return 1 if failure else 0


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('--root', default='', help='thu muc goc gia, dung khi test')
    parser.add_argument('--now', type=int, default=None)
    parser.add_argument('--nginx', default=None, help='duong dan nginx, "none" = khong goi nginx')
    options = parser.parse_args()
    sys.exit(run(options.root, options.now, options.nginx))
