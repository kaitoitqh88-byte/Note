<?php
/**
 * Khung chi tiết một website của site_attack_blocker.php: tự động, thống kê IP, danh sách đang chặn.
 * Được nhúng khi tải trang và trả riêng cho ajax. Dùng các biến $siteState, $analysis, $blocklist... của trang đó.
 */
if (!isset($siteState, $analysis) || !function_exists('sabEscape')) {
    http_response_code(404);
    exit;
}
$hooked = $siteState['vhost'] !== null && SiteAttackBlocker::hasHook($siteState['vhost']);
    $usingRealIpLog = strpos($siteState['source'], SiteAttackBlocker::LOG_DIR . '/') === 0; ?>
    <section class="sab-card" id="sab-detail-head" data-vps="<?= sabEscape($selectedVpsId) ?>" data-site="<?= sabEscape($selectedSite) ?>"
        data-hooked="<?= $hooked ? 1 : 0 ?>" data-auto="<?= $siteState['auto']['enabled'] ? 1 : 0 ?>" data-blocked="<?= count($blocklist) ?>">
        <p class="sab-muted">VPS: <code><?= sabEscape((string) ($vpsList[(int) $selectedVpsId]['ip'] ?? '')) ?></code></p>
        <h2><?= sabEscape($selectedSite) ?>
            <?php if ($hooked): ?><span class="sab-badge on">Bảo vệ đang bật</span>
            <?php else: ?><span class="sab-badge">Chưa bật bảo vệ</span><?php endif; ?></h2>
        <p class="sab-muted">Nguồn log: <code><?= sabEscape($siteState['source']) ?></code> ·
            <?= number_format($analysis['parsed_lines']) ?> dòng ·
            từ <?= sabEscape((string) $analysis['first_time']) ?> đến <?= sabEscape((string) $analysis['last_time']) ?> ·
            <?= $analysis['suggested_count'] ?> IP được đề xuất chặn</p>

        <?php if (!$hooked && count($blocklist) > 0): ?>
            <p class="sab-error">Website có danh sách chặn nhưng vhost đã mất hook (thường do sửa website trong aaPanel). Bấm “Chặn IP đã chọn” để cài lại.</p>
        <?php endif; ?>
        <?php if ($analysis['cloudflare_share'] > 0.5 && !$usingRealIpLog): ?>
            <div class="sab-note">Log này chủ yếu là IP Cloudflare (<?= (int) round($analysis['cloudflare_share'] * 100) ?>%), nên chưa thấy IP thật của kẻ tấn công.
                Bấm “Bật bảo vệ” để bắt đầu ghi log IP thật vào <code><?= sabEscape(SiteAttackBlocker::LOG_DIR) ?>/</code>, rồi phân tích lại sau vài phút.</div>
        <?php endif; ?>

    </section>

    <?php $auto = $siteState['auto'];
    $autoLastRun = (int) ($siteState['auto_state']['last_run'] ?? 0);
    $autoError = (string) ($siteState['auto_state']['error'] ?? '');
    $autoWhitelist = $auto['saved'] ? implode("\n", $auto['whitelist']) : $siteState['client']; ?>
    <section class="sab-card" id="sab-auto">
        <h3>Tự động phân tích và chặn
            <?php if ($auto['enabled']): ?><span class="sab-badge on">Đang bật</span><?php else: ?><span class="sab-badge">Đang tắt</span><?php endif; ?></h3>
        <p class="sab-muted">Chạy ngay trên VPS mỗi phút một lần, không cần mở trang này hay bật máy tính của bạn. IP vượt ngưỡng bị chặn tạm thời
            rồi tự gỡ; nếu lúc hết hạn vẫn còn tấn công thì bị chặn tiếp. Googlebot, Bingbot thật không bị chặn.</p>
        <?php if ($auto['enabled'] && ($autoLastRun === 0 || $siteState['now'] - $autoLastRun > 180)): ?>
            <p class="sab-error"><?= $autoLastRun === 0 ? 'Chưa có lần chạy nào. Nếu vừa bật, hãy đợi khoảng 1 phút rồi bấm “Phân tích lại”.'
                : 'Tiến trình tự động đã ngừng ' . intdiv($siteState['now'] - $autoLastRun, 60) . ' phút. Hãy kiểm tra dịch vụ cron trên VPS.' ?></p>
        <?php elseif ($auto['enabled']): ?>
            <p class="sab-muted">Lần chạy gần nhất: <?= max(0, $siteState['now'] - $autoLastRun) ?> giây trước,
                đã đọc <?= number_format((int) ($siteState['auto_state']['lines'] ?? 0)) ?> dòng log<?= !empty($siteState['auto_state']['truncated']) ? ' (log quá lớn, chỉ đọc 32 MB cuối)' : '' ?>.</p>
        <?php endif; ?>
        <?php if ($autoError !== '' && $auto['enabled']): ?><p class="sab-error"><?= sabEscape($autoError) ?></p><?php endif; ?>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
            <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
            <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
            <p><label><input type="checkbox" name="auto_enabled" value="1" <?= $auto['enabled'] ? 'checked' : '' ?>> Bật tự động cho website này</label></p>
            <div class="sab-row">
                <label>Tự gỡ chặn sau (phút)<br><input type="number" name="auto_block_minutes" min="1" max="43200" required value="<?= (int) $auto['block_minutes'] ?>"></label>
                <label>Phân tích log trong (phút)<br><input type="number" name="auto_window_minutes" min="1" max="60" required value="<?= (int) $auto['window_minutes'] ?>"></label>
            </div>
            <p class="sab-muted">Chặn khi một IP đạt một trong các ngưỡng sau trong khoảng phân tích. Đặt 0 để tắt ngưỡng đó.</p>
            <div class="sab-row">
                <?php foreach (['brute' => 'Dò mật khẩu (lần)', 'scan' => 'Quét file nhạy cảm (lần)', 'peak_per_minute' => 'Request trong 1 phút', 'not_found' => 'Lỗi 404 (lần)'] as $key => $label): ?>
                    <label><?= $label ?><br><input type="number" name="auto_thresholds[<?= $key ?>]" min="0" max="100000" required value="<?= (int) $auto['thresholds'][$key] ?>"></label>
                <?php endforeach; ?>
            </div>
            <p><label for="auto-whitelist">IP/CIDR không bao giờ chặn (mỗi dòng một mục)<?= !$auto['saved'] && $siteState['client'] !== '' ? ', đã điền sẵn IP hiện tại của bạn' : '' ?>:</label><br>
                <textarea id="auto-whitelist" name="auto_whitelist" rows="3" cols="50"><?= sabEscape($autoWhitelist) ?></textarea></p>
            <button type="submit" name="action" value="auto_save">Lưu cấu hình tự động</button>
        </form>
        <?php if ($siteState['history'] !== []): ?>
            <h3>Hoạt động gần đây</h3>
            <table class="sab-table">
                <thead><tr><th>Lúc</th><th>Việc</th><th>IP</th><th>Lý do</th></tr></thead>
                <tbody>
                <?php foreach ($siteState['history'] as $event): ?>
                    <tr><td class="sab-muted"><?= sabEscape($event['time']) ?></td>
                        <td><?= sabEscape(['chan' => 'Chặn', 'gia-han' => 'Chặn tiếp', 'go' => 'Gỡ chặn'][$event['kind']] ?? $event['kind']) ?></td>
                        <td><code><?= sabEscape($event['ip']) ?></code></td>
                        <td><?= sabEscape($event['reason']) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="sab-card">
        <h3>Thống kê theo IP</h3>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
            <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
            <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
            <table class="sab-table">
                <thead><tr><th><input type="checkbox" id="sab-select-suggested" checked title="Chọn các IP đề xuất"></th><th>IP</th><th class="num">Request</th><th class="num">Đỉnh/phút</th><th class="num">Dò MK</th><th class="num">Quét</th><th class="num">404</th><th>Lý do / URL nhiều nhất</th><th>User-Agent</th></tr></thead>
                <tbody>
                <?php foreach ($analysis['ips'] as $ip): ?>
                    <?php $alreadyBlocked = isset($blocklist[$ip['ip']]); ?>
                    <tr class="<?= $ip['suggested'] && !$alreadyBlocked ? 'hot' : '' ?>">
                        <td>
                            <?php if ($ip['protected']): ?><span class="sab-badge" title="Cloudflare / whitelist / nội bộ">Bảo vệ</span>
                            <?php elseif ($alreadyBlocked): ?><span class="sab-badge on">Đã chặn</span>
                            <?php else: ?>
                                <input type="checkbox" name="ips[]" value="<?= sabEscape($ip['ip']) ?>" class="<?= $ip['suggested'] ? 'sab-suggested' : '' ?>" <?= $ip['suggested'] ? 'checked' : '' ?>>
                                <input type="hidden" name="notes[<?= sabEscape($ip['ip']) ?>]" value="<?= sabEscape(implode(', ', $ip['reasons'])) ?>">
                            <?php endif; ?>
                        </td>
                        <td><code><?= sabEscape($ip['ip']) ?></code></td>
                        <td class="num"><?= number_format($ip['requests']) ?></td>
                        <td class="num"><?= number_format($ip['peak_per_minute']) ?></td>
                        <td class="num"><?= number_format($ip['brute']) ?></td>
                        <td class="num"><?= number_format($ip['scan']) ?></td>
                        <td class="num"><?= number_format($ip['not_found']) ?></td>
                        <td>
                            <?php if ($ip['reasons'] !== []): ?><b><?= sabEscape(implode(', ', $ip['reasons'])) ?></b><br><?php endif; ?>
                            <?php foreach ($ip['top_paths'] as $path => $count): ?>
                                <span class="sab-muted"><?= (int) $count ?>× <code><?= sabEscape(mb_strimwidth((string) $path, 0, 70, '…')) ?></code></span><br>
                            <?php endforeach; ?>
                        </td>
                        <td class="sab-muted"><?= sabEscape(mb_strimwidth($ip['top_ua'], 0, 60, '…')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p><label for="manual">Thêm IP/CIDR thủ công (mỗi dòng một mục, CIDR tối thiểu /16 cho IPv4):</label><br>
                <textarea id="manual" name="manual" rows="3" cols="50" placeholder="1.2.3.4&#10;5.6.7.0/24"></textarea></p>
            <p><label for="block-minutes">Thời hạn chặn</label>
                <select id="block-minutes" name="block_minutes">
                    <?php foreach ([0 => 'Vĩnh viễn', 10 => '10 phút', 30 => '30 phút', 60 => '1 giờ', 360 => '6 giờ', 1440 => '1 ngày', 10080 => '7 ngày'] as $value => $label): ?>
                        <option value="<?= $value ?>"><?= $label ?></option>
                    <?php endforeach; ?>
                </select></p>
            <button type="submit" name="action" value="block" onclick="return confirm('Chặn các IP đã chọn cho website này?')"><?= $hooked ? 'Chặn IP đã chọn' : 'Bật bảo vệ và chặn IP đã chọn' ?></button>
            <button type="submit" name="action" value="analyze">Phân tích lại</button>
        </form>
    </section>

    <section class="sab-card">
        <h3>Danh sách đang chặn (<?= count($blocklist) ?>)</h3>
        <?php if ($blocklist === []): ?>
            <p class="sab-muted">Chưa chặn IP nào cho website này.</p>
        <?php else: ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
                <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
                <table class="sab-table">
                    <thead><tr><th></th><th>IP / CIDR</th><th>Thời hạn</th><th>Ghi chú</th></tr></thead>
                    <tbody>
                    <?php foreach ($blocklist as $entry => $note): ?>
                        <tr><td><input type="checkbox" name="entries[]" value="<?= sabEscape((string) $entry) ?>"></td>
                            <td><code><?= sabEscape((string) $entry) ?></code></td>
                            <td><?= sabEscape(sabRemaining(SiteAttackBlocker::entryExpiry($note), $siteState['now'])) ?></td>
                            <td class="sab-muted"><?= sabEscape(preg_replace('/^exp=\d+ (?:auto )?/', '', $note) ?? $note) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <button type="submit" name="action" value="unblock">Gỡ chặn mục đã chọn</button>
            </form>
        <?php endif; ?>
        <?php if ($hooked): ?>
            <form method="post">
                <input type="hidden" name="csrf_token" value="<?= sabEscape($csrf) ?>">
                <input type="hidden" name="vps_id" value="<?= sabEscape($selectedVpsId) ?>">
                <input type="hidden" name="site" value="<?= sabEscape($selectedSite) ?>">
                <button class="danger" type="submit" name="action" value="uninstall"
                    onclick="return confirm('Tắt bảo vệ: gỡ hook khỏi vhost, xóa cấu hình tự động và toàn bộ danh sách chặn của website này?')">Tắt bảo vệ website này</button>
            </form>
        <?php endif; ?>
    </section>
