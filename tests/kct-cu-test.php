<?php
/**
 * Kiểm TGS_Acc_Source::kct_from_catalog — dòng phiếu nhập / trả NCC cũ (trước fix/nhap-kho-kct của tsm) thiếu cờ KCT:
 * thuế 0% + hàng KCT ở danh mục chung → is_kct = 1 (mã thuế KCT, không V00). Không cần WordPress.
 *
 *   php tests/kct-cu-test.php      mã thoát 0 = đạt hết
 */
// [2026-12-11 09:30 AM Võ Hoàng] KCT-CU — test cầu nối tự suy cờ KCT cho dòng phiếu cũ (đóng góp)

define('ABSPATH', __DIR__ . '/');
define('ARRAY_A', 'ARRAY_A');
define('TGS_ACC_BRIDGE_PATH', dirname(__DIR__) . '/');
function apply_filters($tag, $value, ...$args) { return $value; }

/** $wpdb giả: danh mục có KCT01 (KCT), SUA08 (8%); ghi lại mọi câu SQL. */
class Fake_Wpdb
{
    public $base_prefix = 'wp_';
    public $prefix = 'wp_';
    public $sql = [];
    public $has_col = true;
    public $kct = ['KCT01'];
    public function prepare($q, ...$a) { $a = isset($a[0]) && is_array($a[0]) ? $a[0] : $a; foreach ($a as $v) $q = preg_replace('/%s/', "'" . $v . "'", $q, 1); return $q; }
    public function get_var($q) { $this->sql[] = $q; return $this->has_col ? 'global_product_is_kct' : null; }
    public function get_col($q) {
        $this->sql[] = $q;
        preg_match_all("/'([^']*)'/", $q, $m);
        return array_values(array_intersect($this->kct, $m[1]));
    }
}
$GLOBALS['wpdb'] = new Fake_Wpdb();
require TGS_ACC_BRIDGE_PATH . 'includes/class-tgs-acc-source.php';

$ok = 0; $fail = 0;
$check = function ($name, $cond) use (&$ok, &$fail) { if ($cond) { $ok++; echo "  ok  {$name}\n"; } else { $fail++; echo "SAI: {$name}\n"; } };
$line = function ($sku, $pct, $kct = 0, $tax = 0) { return ['sku' => $sku, 'tax_percent' => $pct, 'is_kct' => $kct, 'tax_amount' => $tax]; };

$out = TGS_Acc_Source::kct_from_catalog([
    7 => [$line('KCT01', '0'), $line('SUA08', '8', 0, 8000), $line('SUA08', '0'), $line('KCT01', '8', 0, 800)],
    9 => [$line('KCT01', null), $line('KCT01', '0', 0, 500)],
]);
$check('K1 dòng cũ thuế 0% hàng KCT → is_kct 1', $out[7][0]['is_kct'] === 1);
$check('K2 hàng chịu thuế 8% giữ nguyên', empty($out[7][1]['is_kct']));
$check('K3 thuế 0% nhưng hàng không KCT → giữ 0 (gửi V00 / R00 như người lập)', empty($out[7][2]['is_kct']));
$check('K4 người lập ghi thuế 8% cho hàng KCT → giữ số người lập', empty($out[7][3]['is_kct']));
$check('K5 thuế suất trống (NULL) hàng KCT → is_kct 1', $out[9][0]['is_kct'] === 1);
$check('K6 có tiền thuế → không suy KCT', empty($out[9][1]['is_kct']));
$check('K7 chỉ đọc: không có câu ghi', !preg_grep('/^\s*(INSERT|UPDATE|DELETE|REPLACE|ALTER)/i', $GLOBALS['wpdb']->sql));

$GLOBALS['wpdb']->sql = [];
$same = [1 => [$line('SUA08', '8', 0, 8000), $line('KCT01', '0', 1)]];
$check('K8 không dòng nào cần suy → không truy vấn', TGS_Acc_Source::kct_from_catalog($same) === $same && !$GLOBALS['wpdb']->sql);

$GLOBALS['wpdb']->has_col = false;
$old = [1 => [$line('KCT01', '0')]];
$check('K9 bảng chưa có cột is_kct → giữ nguyên, không lỗi', TGS_Acc_Source::kct_from_catalog($old) === $old);

echo "KẾT QUẢ: {$ok} đạt, {$fail} sai\n";
exit($fail ? 1 : 0);
