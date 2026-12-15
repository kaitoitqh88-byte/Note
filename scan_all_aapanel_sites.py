#!/usr/bin/env python3
import os
import re
import subprocess
import sys
import time
from pathlib import Path

BASE_DIR = Path(sys.argv[1] if len(sys.argv) > 1 else "/www/wwwroot")
OUT_DIR = Path(sys.argv[2] if len(sys.argv) > 2 else "/root/wp_all_scans")

PHP_EXTS = {".php", ".phtml", ".php5", ".php7", ".php8", ".phar", ".inc"}
UPLOAD_DANGEROUS_EXTS = {".php", ".phtml", ".php5", ".php7", ".php8", ".phar", ".sh", ".py", ".pl", ".cgi", ".exe"}

PATTERNS = [
    (r"\b(eval|assert|create_function|call_user_func_array)\s*\(", "Thực thi hàm động"),
    (r"\b(exec|shell_exec|system|passthru|proc_open|popen|pcntl_exec)\s*\(", "Gọi lệnh hệ thống OS"),
    (r"\b(base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|convert_uuencode)\s*\(", "Hàm giải mã/nén"),
    (r"phar://", "Truy cập giao thức phar://"),
    (r"__HALT_COMPILER\s*\(\s*\)", "Chứa __HALT_COMPILER (PHAR)"),
    (r"\$_(GET|POST|REQUEST|COOKIE|SERVER)\s*\[[^\]]+\]\s*\(", "Thực thi trực tiếp superglobal ($_GET/$_POST/...)"),
    (r"(?:\\x[0-9a-fA-F]{2}){8,}", "Chuỗi hex escape dài"),
    (r"[A-Za-z0-9+/]{160,}={0,2}", "Chuỗi base64 dài bất thường"),
    (r"(?:c99shell|r57shell|wso|b374k|filesman|indoxploit|alfa-shell|p0wny|webshell)", "Chữ ký webshell"),
]

COMPILED = [(re.compile(pat, re.IGNORECASE), label) for pat, label in PATTERNS]


def has_immutable_flag(file_path: Path) -> bool:
    try:
        res = subprocess.run(["lsattr", "-d", str(file_path)], capture_output=True, text=True, timeout=3)
        if res.returncode == 0 and res.stdout:
            return "i" in res.stdout.strip().split()[0]
    except Exception:
        pass
    return False


def scan_site(site_dir: Path, report_path: Path):
    total_files = 0
    flagged_files = 0
    lines_out = []

    for root_dir, dirs, files in os.walk(site_dir):
        dirs[:] = [d for d in dirs if d not in {".git", "node_modules", "cache", "w3tc-config", "et-cache"}]
        for fname in files:
            fpath = Path(root_dir) / fname
            ext = fpath.suffix.lower()
            if ext not in (PHP_EXTS | UPLOAD_DANGEROUS_EXTS):
                continue

            try:
                st = fpath.stat()
                if st.st_size == 0 or st.st_size > 5 * 1024 * 1024:
                    continue
            except OSError:
                continue

            total_files += 1
            parts_lower = [p.lower() for p in fpath.parts]
            in_uploads = "uploads" in parts_lower
            in_core = ("wp-includes" in parts_lower) or ("wp-admin" in parts_lower)
            reasons = []

            if in_uploads and ext in UPLOAD_DANGEROUS_EXTS:
                reasons.append((0, f"File {ext} trong uploads"))

            if ext in PHP_EXTS and has_immutable_flag(fpath):
                reasons.append((0, "Khóa cờ immutable (+i)"))

            if ext in PHP_EXTS:
                try:
                    content = fpath.read_text(encoding="utf-8", errors="ignore")
                except OSError:
                    content = ""

                for idx, line in enumerate(content.splitlines(), start=1):
                    if len(line) > 4500:
                        reasons.append((idx, f"Dòng dài {len(line)} ký tự"))
                    for rx, label in COMPILED:
                        if rx.search(line):
                            if in_core and label == "Chuỗi base64 dài bất thường" and len(line) < 2000:
                                continue
                            reasons.append((idx, label))

            if reasons:
                flagged_files += 1
                mtime = time.strftime("%Y-%m-%d %H:%M:%S", time.localtime(st.st_mtime))
                lines_out.append(f"[!] {fpath} | mtime: {mtime}")
                seen = set()
                for ln, desc in reasons:
                    if (ln, desc) not in seen:
                        seen.add((ln, desc))
                        loc = f"dòng {ln}" if ln > 0 else "vị trí/thuộc tính"
                        lines_out.append(f"    - ({loc}) {desc}")
                lines_out.append("")

    report_path.write_text("\n".join(lines_out), encoding="utf-8")
    return total_files, flagged_files


def main():
    if not BASE_DIR.exists():
        print(f"[!] Thư mục không tồn tại: {BASE_DIR}")
        sys.exit(1)

    OUT_DIR.mkdir(parents=True, exist_ok=True)
    site_dirs = sorted([p for p in BASE_DIR.iterdir() if p.is_dir()])

    if not site_dirs:
        print(f"[!] Không có thư mục site nào trong {BASE_DIR}")
        sys.exit(1)

    t0 = time.time()
    print(f"[*] Tìm thấy {len(site_dirs)} thư mục trong {BASE_DIR}. Bắt đầu quét...")
    print("-" * 75)

    grand_flagged = 0
    for sdir in site_dirs:
        rep_file = OUT_DIR / f"{sdir.name}.log"
        scanned, flagged = scan_site(sdir, rep_file)
        grand_flagged += flagged
        status = "CẢNH BÁO" if flagged > 0 else "SẠCH/Ít rủi ro"
        print(f"{sdir.name:<35} | Quét: {scanned:<5} | Nghi ngờ: {flagged:<4} | {status}")

    print("-" * 75)
    print(f"[*] Hoàn tất sau {time.time() - t0:.2f}s | Tổng file nghi ngờ: {grand_flagged}")
    print(f"[*] Log chi tiết từng site lưu tại: {OUT_DIR}/")


if __name__ == "__main__":
    main()