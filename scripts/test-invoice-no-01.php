<?php
/**
 * InvoiceNoFormat gate on duplicate_invoice_no check — isolation + E2E.
 *
 * Covers:
 *   [FMT-01] isValidNear: 20-digit → true
 *   [FMT-02] isValidNear: 19-digit / 21-digit → false; 8-digit → true
 *   [FMT-03] isValidNear: whitespace-tolerant, full-width-digit-tolerant
 *   [FMT-04] isValidNear: empty / letters / Chinese → false
 *   [DRIFT-01] Drift detection: INV_NO_FORMAT pattern (from risk_rules) vs InvoiceNoFormat
 *              - DRIFT-01c pure-digit samples: checkRegex verdict == InvoiceNoFormat verdict
 *              - DRIFT-01d InvoiceNoFormat::PATTERN constant === risk_rules.pattern (string equality)
 *   [E2E-01] Two 19-digit identical invoice_nos → INV_NO_FORMAT HIT, INV_DUP_INVOICE SKIPPED by gate
 *   [E2E-02] Two 20-digit identical invoice_nos → INV_DUP_INVOICE HIT
 *   [E2E-03] One 20-digit + one 19-digit (same 19-prefix) → INV_DUP_INVOICE NO HIT
 *
 * Does NOT touch SyncDocumentFromTaskAction or documents.invoice_no write path.
 */
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
require __DIR__ . '/guard.php';

use App\Models\Document;
use App\Models\RiskRule;
use App\Support\InvoiceNoFormat;
use App\Services\Actions\Document\EvaluateDocumentRiskAction;
use App\Services\Actions\Document\RecomputeDocumentRiskAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

if (! $app->environment('testing') || DB::connection()->getDatabaseName() !== 'saas_ai_test') {
    fwrite(STDERR, "REFUSE: not testing/saas_ai_test\n");
    exit(1);
}

$passes = 0;
$total  = 0;

function check($label, $ok): void {
    global $passes, $total;
    $total++; $passes += $ok;
    echo ($ok ? '  ✅' : '  ❌') . " {$label}\n";
}

// ── Reset: tenant-owned rules only; platform rules (tenant_id IS NULL) stay intact ──
Cache::flush();
DB::select('SET FOREIGN_KEY_CHECKS=0');
DB::table('risk_flags')->delete();
DB::table('document_uploads')->delete();
DB::table('documents')->delete();
DB::table('clients')->delete();
DB::table('tenant_invitations')->delete();
DB::table('tenant_members')->delete();
DB::table('tenants')->delete();
DB::table('personal_access_tokens')->delete();
DB::table('audit_logs')->delete();
DB::table('users')->delete();
DB::table('risk_rules')->whereNotNull('tenant_id')->delete();
DB::select('SET FOREIGN_KEY_CHECKS=1');

// ── Seed helpers ──
function seedTenantMemberClient(): array {
    $tenantId = (int) DB::table('tenants')->insertGetId([
        'code'           => 'TINV' . substr(strtoupper(bin2hex(random_bytes(4))), 0, 6),
        'name'           => 'InvoiceNoFormat Test Tenant',
        'contact_name'   => 'Test Contact',
        'contact_phone'  => '13800000000',
        'status'         => 1,
        'plan_code'      => 'trial',
        'plan_started_at' => now()->toDateString(),
        'plan_expires_at' => now()->addDays(14)->toDateString(),
        'created_at'     => now(),
        'updated_at'     => now(),
    ]);
    $userId = (int) DB::table('users')->insertGetId([
        'phone'      => '138' . str_pad(random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
        'password'   => bcrypt('testpass123'),
        'name'       => 'Test Owner',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $memberId = (int) DB::table('tenant_members')->insertGetId([
        'tenant_id'  => $tenantId,
        'user_id'    => $userId,
        'role'       => 'owner',
        'status'     => 1,
        'joined_at'  => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $clientId = (int) \App\Models\Client::query()->create([
        'tenant_id'            => $tenantId,
        'name'                 => 'Client-A',
        'credit_code'          => null,
        'tax_no'               => 'TAX' . substr(strtoupper(bin2hex(random_bytes(4))), 0, 8),
        'taxpayer_type'        => \App\Models\Client::TAXPAYER_GENERAL,
        'accounting_standard'  => \App\Models\Client::STD_GENERAL,
        'contact_name'         => 'C',
        'contact_phone'        => '13900000100',
        'service_start_date'   => now(),
        'status'               => \App\Models\Client::STATUS_ACTIVE,
        'owner_member_id'      => $memberId,
    ])->id;
    return compact('tenantId', 'userId', 'memberId', 'clientId');
}

function seedDoc(array $overrides, int $tenantId, int $clientId, int $memberId): int {
    $base = [
        'tenant_id'      => $tenantId,
        'client_id'      => $clientId,
        'uploaded_by'    => $memberId,
        'doc_type'       => 'invoice',
        'period'         => '2026-11',
        'file_name'      => 'invfmt.pdf',
        'file_path'      => 'private/test/invfmt/' . bin2hex(random_bytes(8)) . '.pdf',
        'file_ext'       => 'pdf',
        'mime_type'      => 'application/pdf',
        'file_size'      => 1000,
        'file_hash'      => 'invfmt-' . bin2hex(random_bytes(16)),
        'source'         => 'manual',
        'status'         => Document::STATUS_SUCCESS,
        'risk_level'     => 0,
        'risk_flag_count' => 0,
        'created_at'     => now(),
        'updated_at'     => now(),
    ];
    return (int) DB::table('documents')->insertGetId(array_merge($base, $overrides));
}

// ═══════════════════════════════════════════════════════════════
//  PART 1 — Pure isValidNear unit tests
// ═══════════════════════════════════════════════════════════════
echo "\n── PART 1: InvoiceNoFormat::isValidNear ──\n";

check('FMT-01  20-digit valid → true',                        InvoiceNoFormat::isValidNear('26320000000123456789') === true);
check('FMT-02a 19-digit too short → false',                    InvoiceNoFormat::isValidNear('2632000000012345678') === false);
check('FMT-02b 21-digit too long  → false',                    InvoiceNoFormat::isValidNear('263200000001234567890') === false);
check('FMT-02c 8-digit valid variant → true',                   InvoiceNoFormat::isValidNear('12345678') === true);
check('FMT-03a 20-digit with half-width spaces → true',         InvoiceNoFormat::isValidNear('2632 0000 0001 2345 6789') === true);
check('FMT-03b 8-digit with mid-space → true (normalises)',    InvoiceNoFormat::isValidNear('123 45678') === true);
check('FMT-03c 20-digit full-width-space → true',               InvoiceNoFormat::isValidNear('２６３２ ００００ ０００１ ２３４５ ６７８９') === true);
check('FMT-04  full-width 20-digit (no spaces) → true',         InvoiceNoFormat::isValidNear('２６３２０００００００１２３４５６７８９') === true);
check('FMT-05a empty string → false',                          InvoiceNoFormat::isValidNear('') === false);
check('FMT-05b whitespace-only → false',                        InvoiceNoFormat::isValidNear('   ') === false);
check('FMT-06a letters mixed → false',                          InvoiceNoFormat::isValidNear('2632A000000123456789') === false);
check('FMT-06b Chinese mixed → false',                          InvoiceNoFormat::isValidNear('2632零零零零零零零一二三') === false);
check('FMT-06c all-letters → false',                            InvoiceNoFormat::isValidNear('ABCDEFGHIJKLMNOPQRST') === false);

// ── PART 1b: isCanonical vs isValidNear — "可直接匹配" vs "近合法" 语义分野 ──
echo "\n── PART 1b: InvoiceNoFormat::isCanonical (for dedup where match) ──\n";

// 同一组样例，near=true 但 canonical=false —— 查重闸门就卡掉这些
check('CAN-01  canonical 20-digit  → canonical=true',   InvoiceNoFormat::isCanonical('26320000000012345678') === true);
check('CAN-02  canonical 8-digit   → canonical=true',   InvoiceNoFormat::isCanonical('12345678') === true);
check('CAN-03  20-digit w/ spaces   → canonical=false (near=tru)', InvoiceNoFormat::isCanonical('2632 0000 0000 1234 5678') === false);
check('CAN-04  full-width 20-digit  → canonical=false (near=tru)', InvoiceNoFormat::isCanonical('２６３２００００００００１２３４５６７８') === false);
check('CAN-05  19-digit             → canonical=false (near=fal)', InvoiceNoFormat::isCanonical('2632000000001234567') === false);
check('CAN-06  letters              → canonical=false (near=fal)', InvoiceNoFormat::isCanonical('ABCDEFGHIJKLMNOPQRST') === false);
check('CAN-07  empty                → canonical=false (near=fal)', InvoiceNoFormat::isCanonical('') === false);

// ═══════════════════════════════════════════════════════════════
//  PART 2 — Drift detection: INV_NO_FORMAT pattern ↔ InvoiceNoFormat
// ═══════════════════════════════════════════════════════════════
echo "\n── PART 2: Drift detection (INV_NO_FORMAT pattern ↔ InvoiceNoFormat) ──\n";

$invNoFormat = RiskRule::query()
    ->where('tenant_id', null)
    ->where('code', 'INV_NO_FORMAT')
    ->first();
check('DRIFT-01a  INV_NO_FORMAT platform rule exists', $invNoFormat !== null);

$pattern = (string) ($invNoFormat?->match_value['pattern'] ?? '');
check('DRIFT-01b  INV_NO_FORMAT has a non-empty pattern', $pattern !== '');

// Graceful downgrade — if rule is missing, PART 2c/2d skip instead of crash.
// PART 3 + E2E-04 must still run; they expose rule-missing issues independently.
if ($invNoFormat === null) {
    echo "  ⛔ DRIFT-01c SKIPPED — INV_NO_FORMAT rule missing\n";
    echo "  ⛔ DRIFT-01d SKIPPED — INV_NO_FORMAT rule missing\n";
} else {

    // Use reflection to call private checkRegex on EvaluateDocumentRiskAction.
    $recompute = new RecomputeDocumentRiskAction();
    $action    = new EvaluateDocumentRiskAction($recompute);
    $refMethod = new ReflectionMethod($action, 'checkRegex');
    $refMethod->setAccessible(true);

    // Samples: pure-digit strings only — normalised value == raw value.
    // (Space/full-width difference between checkRegex strict-match and InvoiceNoFormat
    //  normalise-match is an intentional design split, not a drift.)
    $driftSamples = [
        ['26320000000123456789', true],  // 20-digit valid
        ['12345678',             true],  // 8-digit valid
        ['2632000000012345678',  false], // 19-digit short
        ['263200000001234567890',false], // 21-digit long
        ['1234567',              false], // 7-digit
        ['1234567890123456789012',false], // 22-digit
        ['ABCDEFGHIJKLMNOPQRST', false], // letters
        ['2632A000000123456789', false], // mixed
    ];

    $driftOk = true;
    foreach ($driftSamples as [$raw, $expectValid]) {
        // checkRegex semantics: returns null = NOT hit → format OK; non-null = hit → format BAD.
        $fakeDoc = (object) ['invoice_no' => $raw];
        $regexHit = $refMethod->invoke($action, $invNoFormat, $fakeDoc);
        $regexFormatOk = ($regexHit === null);
        $fmtFormatOk   = InvoiceNoFormat::isValidNear($raw);

        $agree = ($regexFormatOk === $fmtFormatOk);
        if (! $agree) {
            $driftOk = false;
            echo "    MISMATCH sample={$raw} regex_ok=" . ($regexFormatOk ? 'T' : 'F') . " fmt_ok=" . ($fmtFormatOk ? 'T' : 'F') . "\n";
        }
    }
    check('DRIFT-01c  all ' . count($driftSamples) . ' pure-digit samples agree', $driftOk);

    // Direct constant-string equality — prevents silent regex drift across code + DB.
    $refConst        = new ReflectionClass(InvoiceNoFormat::class);
    $internalPattern = trim((string) $refConst->getConstant('PATTERN'), '/');
    check('DRIFT-01d  InvoiceNoFormat::PATTERN == risk_rules.pattern', $internalPattern === $pattern);
}

// ═══════════════════════════════════════════════════════════════
//  PART 3 — End-to-end with EvaluateDocumentRiskAction
// ═══════════════════════════════════════════════════════════════
echo "\n── PART 3: End-to-end EvaluateDocumentRiskAction ──\n";

extract(seedTenantMemberClient()); // $tenantId, $clientId, $memberId

$recompute = new RecomputeDocumentRiskAction();
$action    = new EvaluateDocumentRiskAction($recompute);

// ── E2E-01: Two 19-digit identical invoice_nos ──
$d1 = seedDoc(['invoice_no' => '2632000000012345678'], $tenantId, $clientId, $memberId);
$d2 = seedDoc(['invoice_no' => '2632000000012345678'], $tenantId, $clientId, $memberId);
$action->execute($d1);
$action->execute($d2);

$flagsD1 = DB::table('risk_flags')->where('document_id', $d1)->pluck('rule_code')->all();
$flagsD2 = DB::table('risk_flags')->where('document_id', $d2)->pluck('rule_code')->all();

check('E2E-01a D1 (19-digit): INV_NO_FORMAT HIT (format invalid)',        in_array('INV_NO_FORMAT', $flagsD1, true));
check('E2E-01b D1 (19-digit): INV_DUP_INVOICE NOT HIT (gate skipped)',    ! in_array('INV_DUP_INVOICE', $flagsD1, true));
check('E2E-01c D2 (19-digit): INV_NO_FORMAT HIT',                         in_array('INV_NO_FORMAT', $flagsD2, true));
check('E2E-01d D2 (19-digit): INV_DUP_INVOICE NOT HIT',                   ! in_array('INV_DUP_INVOICE', $flagsD2, true));

// ── E2E-02: Two 20-digit identical invoice_nos ──
$d3 = seedDoc(['invoice_no' => '26320000000123456789'], $tenantId, $clientId, $memberId);
$d4 = seedDoc(['invoice_no' => '26320000000123456789'], $tenantId, $clientId, $memberId);
$action->execute($d3);
$action->execute($d4);

$flagsD3 = DB::table('risk_flags')->where('document_id', $d3)->pluck('rule_code')->all();
$flagsD4 = DB::table('risk_flags')->where('document_id', $d4)->pluck('rule_code')->all();

check('E2E-02a D3 (20-digit): INV_NO_FORMAT NOT HIT (format valid)',      ! in_array('INV_NO_FORMAT', $flagsD3, true));
check('E2E-02b D3 (20-digit): INV_DUP_INVOICE HIT (valid duplicate)',      in_array('INV_DUP_INVOICE', $flagsD3, true));
check('E2E-02c D4 (20-digit): INV_DUP_INVOICE HIT',                        in_array('INV_DUP_INVOICE', $flagsD4, true));

// ── E2E-03: One 20-digit + one 19-digit (same 19-prefix "9999000000001234567") ──
// Use a DIFFERENT 20-digit from E2E-02 so D3/D4 don't pollute this case.
$d5 = seedDoc(['invoice_no' => '99990000000012345678'], $tenantId, $clientId, $memberId); // 20-digit unique
$d6 = seedDoc(['invoice_no' => '9999000000001234567'],  $tenantId, $clientId, $memberId); // 19-digit (same 19-prefix)
$action->execute($d5);
$action->execute($d6);

$flagsD5 = DB::table('risk_flags')->where('document_id', $d5)->pluck('rule_code')->all();
$flagsD6 = DB::table('risk_flags')->where('document_id', $d6)->pluck('rule_code')->all();

// D5 gate passes → where invoice_no='26320000000123456789' → D6 stores '2632000000012345678' → where mismatch → no hit
check('E2E-03a D5 (20-digit): INV_DUP_INVOICE NOT HIT (where mismatch)',   ! in_array('INV_DUP_INVOICE', $flagsD5, true));
// D6 gate skips (invalid format) → duplicate check never runs
check('E2E-03b D6 (19-digit): INV_DUP_INVOICE NOT HIT (gate skipped)',     ! in_array('INV_DUP_INVOICE', $flagsD6, true));
check('E2E-03c D6 (19-digit): INV_NO_FORMAT HIT',                           in_array('INV_NO_FORMAT', $flagsD6, true));

// ── E2E-04: Semantic equivalence group — same underlying number, 4 representations ──
// Use a FRESH tenant/client so PART 3 data cannot pollute "earliest" semantics.
// CRITICAL: seed + execute must be interleaved — one doc at a time — so D_a executes
// with NO prior same-number canonical docs in DB, proving "earliest" semantics.
echo "\n── E2E-04: Semantic equivalence (canonical vs spaced vs full-width vs duplicate) ──\n";

extract(seedTenantMemberClient(), EXTR_PREFIX_ALL | EXTR_SKIP, 'E4'); // E4_tenantId, E4_clientId, E4_memberId

$NUM_CANONICAL = '26320000000012345678';
$NUM_SPACED    = '2632 0000 0000 1234 5678';
$NUM_FULLWIDTH = '２６３２００００００００１２３４５６７８';

// 1) D_a canonical earliest → execute when it's the only doc in this tenant
$da = seedDoc(['invoice_no' => $NUM_CANONICAL], $E4_tenantId, $E4_clientId, $E4_memberId);
$action->execute($da);

// 2) Now seed D_b (spaced) + D_c (full-width) — both skip dedup by gate
$db = seedDoc(['invoice_no' => $NUM_SPACED],    $E4_tenantId, $E4_clientId, $E4_memberId);
$dc = seedDoc(['invoice_no' => $NUM_FULLWIDTH], $E4_tenantId, $E4_clientId, $E4_memberId);
$action->execute($db);
$action->execute($dc);

// 3) D_d canonical duplicate — seed LAST so it naturally sees D_a as prior same-number
$dd = seedDoc(['invoice_no' => $NUM_CANONICAL], $E4_tenantId, $E4_clientId, $E4_memberId);
$action->execute($dd);

// Raw flags per doc — print BEFORE assertions so the user can inspect
echo "  [E2E-04 raw flags]\n";
echo "    D_a (id={$da} inv_no={$NUM_CANONICAL})    canonical earliest →  ";
echo implode(', ', DB::table('risk_flags')->where('document_id', $da)->pluck('rule_code')->all()) . "\n";
echo "    D_b (id={$db} inv_no={$NUM_SPACED})    spaced        →  ";
echo implode(', ', DB::table('risk_flags')->where('document_id', $db)->pluck('rule_code')->all()) . "\n";
echo "    D_c (id={$dc} inv_no={$NUM_FULLWIDTH})  full-width    →  ";
echo implode(', ', DB::table('risk_flags')->where('document_id', $dc)->pluck('rule_code')->all()) . "\n";
echo "    D_d (id={$dd} inv_no={$NUM_CANONICAL})    canonical dup →  ";
echo implode(', ', DB::table('risk_flags')->where('document_id', $dd)->pluck('rule_code')->all()) . "\n";

$fa = DB::table('risk_flags')->where('document_id', $da)->pluck('rule_code')->all();
$fb = DB::table('risk_flags')->where('document_id', $db)->pluck('rule_code')->all();
$fc = DB::table('risk_flags')->where('document_id', $dc)->pluck('rule_code')->all();
$fd = DB::table('risk_flags')->where('document_id', $dd)->pluck('rule_code')->all();

// D_a: earliest canonical → no prior same-number → dedup skipped by id<>self, no INV_DUP_INVOICE. 格式合法 → no INV_NO_FORMAT.
check('E2E-04a D_a (canonical, earliest): INV_DUP_INVOICE NOT HIT',   ! in_array('INV_DUP_INVOICE', $fa, true));
check('E2E-04a2 D_a: INV_NO_FORMAT NOT HIT (canonical is valid)',     ! in_array('INV_NO_FORMAT',   $fa, true));

// D_b: spaced → isCanonical=false → dedup skipped; INV_NO_FORMAT HIT (regex fail on raw string with spaces)
check('E2E-04b D_b (spaced): INV_DUP_INVOICE NOT HIT (gate skipped)',    ! in_array('INV_DUP_INVOICE', $fb, true));
check('E2E-04b2 D_b: INV_NO_FORMAT HIT',                                  in_array('INV_NO_FORMAT',   $fb, true));

// D_c: full-width → isCanonical=false → dedup skipped; INV_NO_FORMAT HIT (regex fails on full-width digits)
check('E2E-04c D_c (full-width): INV_DUP_INVOICE NOT HIT (gate skipped)', ! in_array('INV_DUP_INVOICE', $fc, true));
check('E2E-04c2 D_c: INV_NO_FORMAT HIT',                                    in_array('INV_NO_FORMAT',   $fc, true));

// D_d: last + canonical exact-match to D_a → INV_DUP_INVOICE HIT; 格式合法 → no INV_NO_FORMAT
check('E2E-04d D_d (canonical dup of D_a): INV_DUP_INVOICE HIT',           in_array('INV_DUP_INVOICE', $fd, true));
check('E2E-04d2 D_d: INV_NO_FORMAT NOT HIT (canonical is valid)',          ! in_array('INV_NO_FORMAT',   $fd, true));

// ═══════════════════════════════════════════════════════════════
//  PART 4 — Platform rules count unchanged (should still be 8)
// ═══════════════════════════════════════════════════════════════
echo "\n── PART 4: Platform rule count sanity ──\n";

$platformCount = (int) DB::table('risk_rules')->whereNull('tenant_id')->count();
check('PLATFORM-COUNT platform rules still 8', $platformCount === 8);

// ── Cleanup: only tenant-owned rows; platform rules must stay ──
DB::select('SET FOREIGN_KEY_CHECKS=0');
DB::table('risk_flags')->delete();
DB::table('documents')->delete();
DB::table('clients')->delete();
DB::table('tenant_members')->delete();
DB::table('tenants')->delete();
DB::table('personal_access_tokens')->delete();
DB::table('audit_logs')->delete();
DB::table('users')->delete();
DB::table('risk_rules')->whereNotNull('tenant_id')->delete();
DB::select('SET FOREIGN_KEY_CHECKS=1');

echo "\n──────────────────────────────────\n";
echo "Results: {$passes} / {$total}\n";
echo $passes === $total ? "ALL GREEN\n" : "FAILURES DETECTED\n";
exit($passes === $total ? 0 : 1);
