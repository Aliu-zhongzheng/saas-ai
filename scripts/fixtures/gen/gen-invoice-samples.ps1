# gen-invoice-samples.ps1
# 生成仿官方数电票版式的测试用发票 PDF（虚构企业 + 真实格式数据），并输出 ground truth。
# 用法: pwsh -File scripts\fixtures\gen\gen-invoice-samples.ps1

$ErrorActionPreference = 'Stop'
$root   = 'D:\phpstudy_pro\WWW\saas-ai'
$genDir = Join-Path $root 'scripts\fixtures\gen'
$outDir = Join-Path $root 'scripts\fixtures\samples'
New-Item -ItemType Directory -Force -Path $outDir | Out-Null

$chrome = 'C:\Users\刘中正\AppData\Local\Google\Chrome\Application\chrome.exe'
if (!(Test-Path $chrome)) { throw "chrome not found" }

$tpl = @'
<!doctype html>
<html><head><meta charset="utf-8">
<style>
  @page { size: A4; margin: 0; }
  * { box-sizing: border-box; }
  body { margin:0; background:#fff; font-family:"SimSun","宋体",serif; color:#1a1a1a; }
  .page { width:210mm; height:297mm; padding:18mm 14mm 0 14mm; }
  .sheet { border:1.4pt solid #8a3a2a; padding:0; }
  .hd { display:flex; align-items:flex-start; border-bottom:1pt solid #8a3a2a; padding:3mm 3mm 2mm 3mm; }
  .qr { width:22mm; height:22mm; border:1pt solid #333; display:flex; align-items:center; justify-content:center;
        font-size:7pt; color:#444; letter-spacing:1pt; }
  .tmid { flex:1; text-align:center; padding-top:1mm; }
  .title { font-size:15pt; letter-spacing:2pt; font-weight:bold; }
  .sub { font-size:7pt; color:#8a3a2a; margin-top:1mm; letter-spacing:1pt; }
  .meta { width:52mm; font-size:8.5pt; line-height:1.9; text-align:left; padding-left:2mm; }
  .meta span { color:#333; }
  table { width:100%; border-collapse:collapse; }
  td { border:0.7pt solid #8a3a2a; padding:1.1mm 1.8mm; font-size:8.6pt; line-height:1.5; vertical-align:middle; }
  .lbl { background:#fbf5f2; white-space:nowrap; color:#5a2a1a; }
  .side { width:5mm; text-align:center; writing-mode:vertical-rl; font-size:8pt; color:#5a2a1a; background:#fbf5f2; }
  .party { width:50%; }
  .right { text-align:right; }
  .center { text-align:center; }
  .items td { height:9mm; }
  .total td { background:#fdf8f6; font-weight:bold; }
  .big { font-size:10pt; letter-spacing:1pt; }
  .foot { font-size:8pt; padding:2mm 3mm; display:flex; justify-content:space-between; }
  .note { margin-top:3mm; font-size:7pt; color:#888; text-align:center; letter-spacing:0.5pt; }
</style></head>
<body><div class="page"><div class="sheet">

  <div class="hd">
    <div class="qr">动态二维码</div>
    <div class="tmid">
      <div class="title">电子发票（增值税专用发票）</div>
      <div class="sub">全国统一发票监制章 · 国家税务总局 · {{PROV}}税务局</div>
    </div>
    <div class="meta">
      <div>发票号码：<span>{{INV_NO}}</span></div>
      <div>开票日期：<span>{{DATE}}</span></div>
      <div>校验码：<span>{{CHECK}}</span></div>
    </div>
  </div>

  <table>
    <tr>
      <td class="side">购买方信息</td>
      <td class="party lbl" style="width:14mm">名称：</td>
      <td class="party">{{BUYER}}</td>
      <td class="side">销售方信息</td>
      <td class="party lbl" style="width:14mm">名称：</td>
      <td class="party">{{SELLER}}</td>
    </tr>
    <tr>
      <td class="side"></td>
      <td class="lbl">统一社会信用代码/纳税人识别号：</td>
      <td>{{BUYER_TAX}}</td>
      <td class="side"></td>
      <td class="lbl">统一社会信用代码/纳税人识别号：</td>
      <td>{{SELLER_TAX}}</td>
    </tr>
  </table>

  <table class="items">
    <tr>
      <td class="center lbl" style="width:34mm">项目名称</td>
      <td class="center lbl" style="width:20mm">规格型号</td>
      <td class="center lbl" style="width:9mm">单位</td>
      <td class="center lbl" style="width:11mm">数量</td>
      <td class="center lbl" style="width:19mm">单价</td>
      <td class="center lbl" style="width:20mm">金额</td>
      <td class="center lbl" style="width:13mm">税率/征收率</td>
      <td class="center lbl" style="width:20mm">税额</td>
    </tr>
    {{ITEM_ROWS}}
  </table>

  <table>
    <tr class="total">
      <td class="center lbl" style="width:34mm">合 计</td>
      <td class="center" style="width:20mm">—</td>
      <td class="center" style="width:9mm">—</td>
      <td class="center" style="width:11mm">—</td>
      <td class="center" style="width:19mm">—</td>
      <td class="right" style="width:20mm">￥{{SUM_AMT}}</td>
      <td class="center" style="width:13mm">—</td>
      <td class="right" style="width:20mm">￥{{SUM_TAX}}</td>
    </tr>
    <tr class="total">
      <td class="lbl" style="width:34mm">价税合计（大写）</td>
      <td colspan="4" class="big">{{TOTAL_CN}}</td>
      <td colspan="3" class="right big">（小写）￥{{TOTAL}}</td>
    </tr>
    <tr>
      <td class="side">备注</td>
      <td colspan="7">{{REMARK}}</td>
    </tr>
  </table>

  <div class="foot">
    <div>开票人：{{ISSUER}}</div>
    <div>收款人：{{PAYEE}}</div>
    <div>复核：{{REVIEWER}}</div>
  </div>

</div>
<div class="note">测试样本 · 企业名称与税号均为虚构 · 版式参照国家税务总局数电票样式</div>
</div></body></html>
'@

function New-Invoice {
    param($Name, $Prov, $InvNo, $Date, $Check, $Buyer, $BuyerTax, $Seller, $SellerTax, $Items, $Remark, $Issuer, $Payee, $Reviewer, $TotalCn)

    $sumAmt = ($Items | Measure-Object -Property amt -Sum).Sum
    $sumTax = ($Items | Measure-Object -Property tax -Sum).Sum
    $total  = [decimal]$sumAmt + [decimal]$sumTax

    $rows = ''
    foreach ($it in $Items) {
        $amtF = '{0:N2}' -f $it.amt
        $taxF = '{0:N2}' -f $it.tax
        $rows += "<tr><td class=`"center`">$($it.name)</td><td class=`"center`">$($it.spec)</td><td class=`"center`">$($it.unit)</td><td class=`"center`">$($it.qty)</td><td class=`"right`">$('{0:N2}' -f $it.price)</td><td class=`"right`">$amtF</td><td class=`"center`">$($it.rate)</td><td class=`"right`">$taxF</td></tr>"
    }

    $h = $tpl.
        Replace('{{PROV}}', $Prov).
        Replace('{{INV_NO}}', $InvNo).
        Replace('{{DATE}}', $Date).
        Replace('{{CHECK}}', $Check).
        Replace('{{BUYER}}', $Buyer).
        Replace('{{BUYER_TAX}}', $BuyerTax).
        Replace('{{SELLER}}', $Seller).
        Replace('{{SELLER_TAX}}', $SellerTax).
        Replace('{{ITEM_ROWS}}', $rows).
        Replace('{{SUM_AMT}}', ('{0:N2}' -f $sumAmt)).
        Replace('{{SUM_TAX}}', ('{0:N2}' -f $sumTax)).
        Replace('{{TOTAL_CN}}', $TotalCn).
        Replace('{{TOTAL}}', ('{0:N2}' -f $total)).
        Replace('{{REMARK}}', $Remark).
        Replace('{{ISSUER}}', $Issuer).
        Replace('{{PAYEE}}', $Payee).
        Replace('{{REVIEWER}}', $Reviewer)

    $htmlPath = Join-Path $genDir ($Name + '.html')
    $pdfPath  = Join-Path $outDir ($Name + '.pdf')
    [System.IO.File]::WriteAllText($htmlPath, $h, (New-Object System.Text.UTF8Encoding($false)))
    $fileUri = 'file:///' + ($htmlPath -replace '\\','/')
    & $chrome --headless=new --disable-gpu --no-pdf-header-footer --print-to-pdf="$pdfPath" $fileUri 2>$null | Out-Null
    if (!(Test-Path $pdfPath)) { throw "pdf not generated: $Name" }

    [pscustomobject]@{
        file = "$Name.pdf"
        inv_no = $InvNo
        invoice_date = $Date
        buyer = $Buyer
        buyer_tax = $BuyerTax
        seller = $Seller
        seller_tax = $SellerTax
        amount = [decimal]$sumAmt
        tax_amount = [decimal]$sumTax
        total = [decimal]$total
        items = ($Items | ForEach-Object { @{ name=$_.name; qty=$_.qty; price=$_.price; amt=$_.amt; rate=$_.rate; tax=$_.tax } })
        issuer = $Issuer
    }
}

$gt = @()

# 01 — 13% 货物，单项，标准大额
$gt += New-Invoice -Name 'inv-01-general-13pct' -Prov '四川省' `
  -InvNo '26320000000012345678' -Date '2026年11月28日' -Check '0318 4427 9021 5566' `
  -Buyer '成都锦江云算科技有限公司' -BuyerTax '91510104MA6C8K2X3T' `
  -Seller '四川恒信电子有限公司' -SellerTax '91510100723456789X' `
  -Items @(@{name='计算机配件 USB-C 扩展坞'; spec='DC-310'; unit='个'; qty='10'; price=[decimal]500.00; amt=[decimal]5000.00; rate='13%'; tax=[decimal]650.00}) `
  -Remark '' -Issuer '李敏' -Payee '李敏' -Reviewer '王强' `
  -TotalCn '伍仟陆佰伍拾元整'

# 02 — 6% 服务，单项
$gt += New-Invoice -Name 'inv-02-service-6pct' -Prov '四川省' `
  -InvNo '26320000000012345679' -Date '2026年11月30日' -Check '1182 9930 4417 6620' `
  -Buyer '成都锦江云算科技有限公司' -BuyerTax '91510104MA6C8K2X3T' `
  -Seller '成都智算信息技术服务有限公司' -SellerTax '91510105MA61T8YQ4L' `
  -Items @(@{name='信息技术服务*技术服务费'; spec=''; unit='次'; qty='1'; price=[decimal]12000.00; amt=[decimal]12000.00; rate='6%'; tax=[decimal]720.00}) `
  -Remark '2026年11月系统运维服务' -Issuer '张倩' -Payee '张倩' -Reviewer '刘洋' `
  -TotalCn '壹万贰仟柒佰贰拾元整'

# 03 — 小规模 1% 征收率
$gt += New-Invoice -Name 'inv-03-small-1pct' -Prov '四川省' `
  -InvNo '26320000000012345680' -Date '2026年11月25日' -Check '7720 3318 0055 4412' `
  -Buyer '成都武侯区安顺商贸有限公司' -BuyerTax '91510107MA6D3P9R2W' `
  -Seller '成都高新区启明图文工作室' -SellerTax '92510100MA6B7N1C5K' `
  -Items @(@{name='设计服务*图文设计费'; spec=''; unit='项'; qty='1'; price=[decimal]8600.00; amt=[decimal]8600.00; rate='1%'; tax=[decimal]86.00}) `
  -Remark '小规模纳税人减按1%征收' -Issuer '陈小满' -Payee '陈小满' -Reviewer '陈小满' `
  -TotalCn '捌仟陆佰捌拾陆元整'

# 04 — 多行项目，混合 13% 与 6%
$gt += New-Invoice -Name 'inv-04-multi-mixed' -Prov '四川省' `
  -InvNo '26320000000012345681' -Date '2026年11月20日' -Check '0091 7723 4418 6620' `
  -Buyer '成都锦江云算科技有限公司' -BuyerTax '91510104MA6C8K2X3T' `
  -Seller '四川恒信电子有限公司' -SellerTax '91510100723456789X' `
  -Items @(
    @{name='计算机配件 USB-C 扩展坞'; spec='DC-310'; unit='个'; qty='6'; price=[decimal]500.00; amt=[decimal]3000.00; rate='13%'; tax=[decimal]390.00},
    @{name='电子设备*27英寸显示器'; spec='M27-Q1'; unit='台'; qty='2'; price=[decimal]1450.00; amt=[decimal]2900.00; rate='13%'; tax=[decimal]377.00},
    @{name='信息技术服务*安装调试费'; spec=''; unit='次'; qty='1'; price=[decimal]800.00; amt=[decimal]800.00; rate='6%'; tax=[decimal]48.00}
  ) `
  -Remark '含安装调试' -Issuer '李敏' -Payee '李敏' -Reviewer '王强' `
  -TotalCn '柒仟伍佰壹拾伍元整'

# 05 — 免税 0%，带折扣行（负数）
$gt += New-Invoice -Name 'inv-05-zero-discount' -Prov '四川省' `
  -InvNo '26320000000012345682' -Date '2026年11月18日' -Check '5502 1180 3367 9944' `
  -Buyer '成都天府新区仁和农产品有限公司' -BuyerTax '91510100MA6E2H4T9P' `
  -Seller '成都蒲江绿源农业专业合作社' -SellerTax '93510131MA6C1K7L2M' `
  -Items @(
    @{name='农产品*新鲜蔬菜'; spec=''; unit='公斤'; qty='1200'; price=[decimal]5.00; amt=[decimal]6000.00; rate='免税'; tax=[decimal]0.00},
    @{name='折扣行（蔬菜批量优惠）'; spec=''; unit=''; qty=''; price=[decimal]0.00; amt=[decimal]-300.00; rate='免税'; tax=[decimal]0.00}
  ) `
  -Remark '自产农产品免税，含批量折扣300元' -Issuer '周德胜' -Payee '周德胜' -Reviewer '周德胜' `
  -TotalCn '伍仟柒佰元整'

$gt | ForEach-Object {
    "OK  $($_.file)  total=$($_.total)  amt=$($_.amount)  tax=$($_.tax_amount)"
}

$gtJson = Join-Path $outDir 'ground-truth.json'
$gt | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath $gtJson -Encoding UTF8
"GROUND TRUTH -> $gtJson"
