<?php
namespace app\dms\service;

use think\Db;

/**
 * 生产批记录打印页面渲染服务
 *
 * 需求对应：
 *   4.1 打印页面整体展示当前对应的文件
 *   4.2 文件开头插入生产批记录特有表格（产品名称/规格、产品批量、生产批号）
 *   4.3 每页页脚展示 页码 / 以「记录编号+页码」生成的条形码 / 打印时间
 *   4.4 文件背景加防伪水印，仅打印可见，复印不可复制
 *
 * 关于「复印无法复印」的实现边界（必须说清楚）：
 *   浏览器无法阻止复印机对纸质件的复制。这里采用业界通行的可落地做法——
 *   把水印做成浅灰低对比度的重复文字，并配合 `-webkit-print-color-adjust: exact`
 *   强制打印时输出该颜色。
 *     · 屏幕上：水印几乎不可见（透明度极低），避免影响阅读与截屏盗用；
 *     · 打印时：水印随底色一起印出；
 *     · 复印时：复印机对低对比度灰度的还原会明显衰减甚至丢失，
 *       即使勉强印出也会因原件的二次失真而变形。
 *   这是「提高仿制门槛」而非密码学意义上的防伪，交付文档中已注明。
 *
 * Class PrintPageService
 * @package app\dms\service
 */
class PrintPageService
{
    /**
     * 构建完整打印页 HTML
     *
     * @param array  $record     业务数据（生产批记录或记录管理的记录行）
     * @param string $contentHtml 文档正文 HTML
     * @param array  $opt 支持：
     *   print_time 打印时间
     *   mode       print=整份打印 / reprint=补打
     *   pages      补打时指定的页码数组，如 [2,5,7]
     *   biz        pb=生产批记录（默认）/ record=记录管理
     *   record_pages 记录页页数（仅 record）：封面 1 页 + 记录页内容重复 N 次 + 签批 1 页
     * @return string
     */
    public static function build(array $record, $contentHtml, array $opt = [])
    {
        $printTime = isset($opt['print_time']) ? $opt['print_time'] : date('Y-m-d H:i:s');
        $recordNo  = isset($record['record_no']) ? $record['record_no'] : '';
        $recordId  = isset($record['id']) ? (int) $record['id'] : 0;
        $mode      = isset($opt['mode']) ? $opt['mode'] : 'print';
        $reprintPages = isset($opt['pages']) && is_array($opt['pages']) ? $opt['pages'] : [];
        // 补打序号：第几次补打（补打前 reprint_total + 1），用于生成唯一补打条码
        $reprintSeq = isset($opt['reprint_seq']) ? (int) $opt['reprint_seq'] : 0;
        // 业务类型：只有页眉表格、标题、条码前缀与完成回调不同，版式与页脚完全共用
        $biz = (isset($opt['biz']) && $opt['biz'] === 'record') ? 'record' : 'pb';

        // 记录页页数：只对记录打印生效，批记录仍按内容自然分页
        $recordPages = 0;
        if ($biz === 'record') {
            $recordPages = RecordDocSplitService::normalizePages(
                isset($opt['record_pages']) ? $opt['record_pages'] : RecordDocSplitService::DEFAULT_RECORD_PAGES
            );
        }

        if ($biz === 'record') {
            $bodyContent = self::buildRecordBody($record, $contentHtml, $recordPages, $mode, $reprintPages);
        } else {
            $headerTable = self::buildHeaderTable($record, $biz);
            $bodyContent = self::injectHeader($contentHtml, $headerTable);
        }

        $html  = self::docHead($biz);
        $html .= self::toolbar($record, $mode, $reprintPages, $biz, $recordPages, $reprintSeq);
        // 水印不用单个绝对定位层（那样只会盖住文档顶部），
        // 改为在每个 .print-page 上用重复的背景图铺满整页，见 css() 中的 .print-page::before
        $html .= self::badgeTemplate($mode);
        $html .= '<div class="print-root" id="printRoot"></div>';

        // 源内容容器：前端脚本读它做分页，分页完成后隐藏
        $html .= '<div id="sourceContent" class="source-content">' . $bodyContent . '</div>';

        // 页脚模板：每页克隆一份，页码与条码由前端按页填充
        $html .= self::footerTemplateHtml($recordNo, $printTime);

        $html .= self::configScript($recordId, $recordNo, $mode, $reprintPages, $reprintSeq, $biz, $recordPages);
        $html .= self::docFootHtml();

        return $html;
    }

    /**
     * 记录打印的正文装配（封面 / 记录页×N / 签批）
     *
     * 需求：申请时填写的是「记录页页数」，指除封面页与签批页之外的记录页数量。
     * 例如填 10 → 封面 1 页 + 记录页内容重复 10 次（各占 1 页）+ 签批 1 页 = 12 页。
     *
     * 实现方式：三段各自包在带 data 标记的容器里，记录页容器带 data-record-multi="N"，
     * 由前端打印脚本按 N 克隆出 N 份、每份独占一页。这样服务端不需要预先分页，
     * 也能保证「页数由申请值决定」而不是由内容高度决定。
     *
     * 补打模式（mode=reprint）：
     *   需求 4.1 要求「整体展示之前补打的页码对应的页面」，因此这里不再按记录页页数展开，
     *   而是按整份打印的完整页序（封面 → 记录页 1..N → 签批）逐段打到 DOM 上，
     *   每段标一个 data-doc-page="原页码"，由前端只保留补打申请里指定的那些页码。
     *   这样补打件的页码、条码与原件的编号完全对得上，能归入同一份档案。
     *
     * @param array  $record
     * @param string $contentHtml
     * @param int    $recordPages
     * @param string $mode        print|reprint
     * @param array  $reprintPages 补打页码（保留原编号）
     * @return string
     */
    private static function buildRecordBody(array $record, $contentHtml, $recordPages, $mode = 'print', array $reprintPages = [])
    {
        $split = RecordDocSplitService::split($contentHtml);
        $recordPages = RecordDocSplitService::normalizePages($recordPages);
        $isReprint = ($mode === 'reprint');

        $html  = '';
        // 封面页：一份记录只有 1 页，不参与重复
        if ($split['has_cover']) {
            $html .= '<div class="rec-section rec-section-cover" data-rec-section="cover" data-doc-page="1">'
                . $split['cover'] . '</div>';
        }

        $coverCount = $split['has_cover'] ? 1 : 0;

        // 记录页：带重复次数，前端按次数克隆。
        // 补打时不需要展开（只可能出现其中几页），交给前端按页码筛，避免多克隆 N 份空内容
        $html .= '<div class="rec-section rec-section-records" data-rec-section="records"'
            . ' data-record-multi="' . ($isReprint ? 1 : $recordPages) . '"'
            . ' data-record-total="' . $recordPages . '"'
            . ' data-doc-page-start="' . ($coverCount + 1) . '">'
            . $split['records'] . '</div>';

        // 签批页：一份记录只有 1 页
        if ($split['has_sign']) {
            $html .= '<div class="rec-section rec-section-sign" data-rec-section="sign"'
                . ' data-doc-page="' . ($coverCount + $recordPages + 1) . '">'
                . $split['sign'] . '</div>';
        }

        return $html;
    }

    /**
     * 补打红色圆形徽章模板（页眉）
     *
     * 需求 4.3：文件每页的页眉处展示补打红色圆形徽章。
     * 只有补打模式才注入。用模板 + 前端克隆的方式贴在每页页眉，
     * 保证一页都不缺，且不参与正文分页计算。
     *
     * @param string $mode print|reprint
     * @return string
     */
    private static function badgeTemplate($mode)
    {
        if ($mode !== 'reprint') {
            return '';
        }
        return '<div class="reprint-badge" id="reprintBadgeTemplate" style="display:none">补打</div>';
    }

    /**
     * 顶部操作栏（打印时自动隐藏）
     *
     * @param array  $record
     * @param string $mode
     * @param array  $reprintPages
     * @param string $biz pb|record
     * @param int    $recordPages 记录页页数（仅 record）
     * @param int    $reprintSeq  补打版本（仅记录补打）
     * @return string
     */
    private static function toolbar(array $record, $mode = 'print', array $reprintPages = [], $biz = 'pb', $recordPages = 0, $reprintSeq = 0)
    {
        $esc = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };
        $isRecord = ($biz === 'record');
        $bizLabel = $isRecord ? '记录' : '生产批记录';
        // 记录只有记录编号/名称，没有产品与批号，标题需按业务拼装
        $title = $isRecord
            ? ($esc(isset($record['record_no']) ? $record['record_no'] : '') . ' · '
                . $esc(isset($record['record_name']) ? $record['record_name'] : ''))
            : ($esc($record['record_no']) . ' · '
                . $esc($record['product_name']) . ' · 批号 ' . $esc($record['batch_no']));

        $isReprint = ($mode === 'reprint');
        $modeLabel = $isReprint ? '补打' : '打印';

        $pageInfo = '';
        if ($isReprint && !empty($reprintPages)) {
            $pageInfo = '<span class="pt-hint" style="color:#CC0E3A;font-weight:600;">'
                . '补打页码：' . $esc(\app\dms\service\ProductionBatchFlowService::formatPageRange($reprintPages))
                . '</span>';
        }

        $tip = $isReprint
            ? '补打后本次授权即失效，再次补打需重新申请'
            : '打印后本次授权即失效，再次打印需重新申请';

        // 记录打印给出「封面 + 记录页 N + 签批」的构成说明，让用户在打印前核对页数
        $compose = '';
        if ($isRecord && !$isReprint) {
            $compose = '记录页 ' . (int) $recordPages . ' 页';
        }

        // 记录补打：明确本次只输出申请里的那几页，且条码带 -R{补打版本}
        if ($isRecord && $isReprint && $reprintSeq > 0) {
            $compose = '仅输出申请的 ' . count($reprintPages) . ' 页 · 补打版本 R' . (int) $reprintSeq;
        }

        return '<div class="print-toolbar no-print' . ($isReprint ? ' is-reprint' : '') . '">'
            . '<div class="pt-title">' . $bizLabel . $modeLabel . ' —— ' . $title . '</div>'
            . '<div class="pt-actions">'
            . $pageInfo
            . ($compose !== ''
                ? '<span class="pt-hint" style="color:#0958d9;">'
                    // 补打只输出申请的页码，不能说「另含封面/签批」，那是整份打印的口径
                    . ($isRecord && $isReprint ? '' : '本次申请：')
                    . $compose
                    . ($isReprint ? '' : '（另含封面 1 页、签批 1 页）')
                    . '</span>'
                : '')
            . '<span class="pt-hint" id="pageHint">正在排版...</span>'
            . '<span class="pt-hint" id="printTip">' . $tip . '</span>'
            . '<button class="pt-btn" onclick="window.close()">关闭</button>'
            . '<button class="pt-btn primary" id="btnDoPrint" onclick="window.__pbPrintDo()">' . $modeLabel . '</button>'
            . '</div></div>';
    }

    /**
     * 页脚模板（供本模块与受控打印 DocPrintPageService 共用）
     *
     * @param string $recordNo
     * @param string $printTime
     * @return string
     */
    public static function footerTemplateHtml($recordNo, $printTime)
    {
        $esc = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };

        return '<div class="page-footer" id="footerTemplate" style="display:none">'
            . '<div class="pf-left pf-page-no">页码：1 / 1</div>'
            . '<div class="pf-center"><div class="pf-barcode"></div>'
            . '<div class="pf-barcode-text"></div></div>'
            . '<div class="pf-right">打印时间：' . $esc($printTime) . '</div>'
            . '</div>';
    }

    /**
     * 注入前端脚本所需配置与 Code128 编码表
     *
     * @param int    $recordId
     * @param string $recordNo
     * @param string $mode    print|reprint
     * @param array  $pages   补打页码
     * @param int    $reprintSeq 补打序号
     * @param string $biz     pb|record
     * @return string
     */
    private static function configScript($recordId, $recordNo, $mode = 'print', array $pages = [], $reprintSeq = 0, $biz = 'pb', $recordPages = 0)
    {
        $patterns = BarcodeService::patternsJson();
        $isReprint = ($mode === 'reprint');
        $isRecord  = ($biz === 'record');

        // 完成回调按业务分流：记录打印 / 记录补打各走记录模块自己的接口，
        // 由它写 dms_record_print_log 并重置对应的授权状态
        if ($isRecord) {
            $finishUrl = $isReprint
                ? '/dms/record_manage/record_finish_reprint'
                : '/dms/record_manage/record_finish_print';
        } else {
            $finishUrl = $isReprint
                ? '/dms/record_manage/production_batch_finish_reprint'
                : '/dms/record_manage/production_batch_finish_print';
        }

        $cfg = json_encode([
            'recordId'  => (int) $recordId,
            'recordNo'  => (string) $recordNo,
            'mode'      => $isReprint ? 'reprint' : 'print',
            // 前端脚本据此选择条码前缀：pb → PB{id}，record → RC{id}
            'biz'       => $isRecord ? 'record' : 'pb',
            // 记录页页数：前端按此把记录页内容克隆成 N 页（封面/签批各 1 页，不重复）
            'recordPages' => $isRecord ? RecordDocSplitService::normalizePages($recordPages) : 0,
            // 补打只渲染这些页码；整份打印为空数组表示全部
            'pages'     => $isReprint ? array_values(array_map('intval', $pages)) : [],
            // 补打版本（R1/R2/R3…）：前端据此给每页条码追加 -R{n}，与打印条码组成补打条码
            'reprintSeq' => $isReprint ? (int) $reprintSeq : 0,
            // 记录补打要按「整份完整页序」先排版再按页码筛，因此这里额外告诉前端记录页总页数
            'recordTotalPages' => $isRecord
                ? RecordDocSplitService::normalizePages($recordPages)
                : 0,
            'finishUrl' => $finishUrl,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 用文件修改时间做版本号，避免浏览器缓存旧脚本
        $jsFile = ROOT_PATH . 'public/static3/js/production-batch-print.js';
        $ver = file_exists($jsFile) ? (string) filemtime($jsFile) : '1';

        return '<script>window.__CODE128_PATTERNS__ = ' . $patterns . ';'
            . 'window.__PB_PRINT__ = ' . $cfg . ';</script>'
            . '<script src="/static3/js/production-batch-print.js?v=' . $ver . '"></script>';
    }

    /**
     * 页眉表格
     *
     * 生产批记录与记录管理的表头字段完全不同：
     *   · 批记录：产品名称/规格、产品批量、生产批号、记录编号
     *   · 记录  ：记录编号、记录名称、来源文档、发放对象
     * 版式（表格边框、字号、44/22% 列宽）保持一致，只是行内容不同。
     *
     * @param array  $record
     * @param string $biz pb|record
     * @return string
     */
    private static function buildHeaderTable(array $record, $biz = 'pb')
    {
        $esc = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };

        if ($biz === 'record') {
            $recordNo   = isset($record['record_no']) ? $record['record_no'] : '';
            $recordName = isset($record['record_name']) ? $record['record_name'] : '';
            $docCode    = isset($record['doc_code']) ? $record['doc_code'] : '';
            $docVersion = isset($record['doc_version']) ? $record['doc_version'] : '';
            $category   = isset($record['category_name']) ? $record['category_name'] : '';
            $issueTarget = isset($record['issue_target_name']) && $record['issue_target_name'] !== ''
                ? $record['issue_target_name']
                : (isset($record['issue_target']) ? $record['issue_target'] : '');
            $createName = isset($record['create_user_name']) ? $record['create_user_name'] : '';
            $createTime = isset($record['create_time']) ? $record['create_time'] : '';

            $docText = trim($docCode . ($docVersion !== '' ? (' ' . $docVersion) : ''));

            $html  = '<table class="pb-header-table">';
            $html .= '<thead><tr>';
            $html .= '<th colspan="2">记录</th>';
            $html .= '<th colspan="2">' . $esc($recordName) . '</th>';
            $html .= '</tr></thead><tbody>';
            $html .= '<tr>';
            $html .= '<td class="pb-label">记录编号</td>';
            $html .= '<td class="pb-value" colspan="3">' . $esc($recordNo) . '</td>';
            $html .= '</tr><tr>';
            $html .= '<td class="pb-label">来源文档</td>';
            $html .= '<td class="pb-value">' . $esc($docText) . '</td>';
            $html .= '<td class="pb-label">分类</td>';
            $html .= '<td class="pb-value">' . $esc($category) . '</td>';
            $html .= '</tr><tr>';
            $html .= '<td class="pb-label">发放对象</td>';
            $html .= '<td class="pb-value">' . $esc($issueTarget !== '' ? $issueTarget : '—') . '</td>';
            $html .= '<td class="pb-label">创建人</td>';
            $html .= '<td class="pb-value">' . $esc($createName) . '</td>';
            $html .= '</tr><tr>';
            $html .= '<td class="pb-label">创建时间</td>';
            $html .= '<td class="pb-value" colspan="3">' . $esc($createTime) . '</td>';
            $html .= '</tr>';
            $html .= '</tbody></table>';

            return $html;
        }

        $product   = isset($record['product_name']) ? $record['product_name'] : '';
        $qty       = isset($record['product_batch_qty']) ? $record['product_batch_qty'] : '';
        $batchNo   = isset($record['batch_no']) ? $record['batch_no'] : '';
        $recordNo  = isset($record['record_no']) ? $record['record_no'] : '';
        $tplName   = isset($record['template_name']) ? $record['template_name'] : '';

        $html  = '<table class="pb-header-table">';
        $html .= '<thead><tr>';
        $html .= '<th colspan="2">生产批记录</th>';
        $html .= '<th colspan="2">' . $esc($tplName) . '</th>';
        $html .= '</tr></thead><tbody>';
        $html .= '<tr>';
        $html .= '<td class="pb-label">产品名称/规格</td>';
        $html .= '<td class="pb-value" colspan="3">' . $esc($product) . '</td>';
        $html .= '</tr><tr>';
        $html .= '<td class="pb-label">产品批量</td>';
        $html .= '<td class="pb-value">' . $esc($qty) . '</td>';
        $html .= '<td class="pb-label">生产批号</td>';
        $html .= '<td class="pb-value">' . $esc($batchNo) . '</td>';
        $html .= '</tr><tr>';
        $html .= '<td class="pb-label">记录编号</td>';
        $html .= '<td class="pb-value" colspan="3">' . $esc($recordNo) . '</td>';
        $html .= '</tr>';
        $html .= '</tbody></table>';

        return $html;
    }

    /**
     * 把页眉表格插到正文最前面
     *
     * @param string $contentHtml
     * @param string $headerTable
     * @return string
     */
    private static function injectHeader($contentHtml, $headerTable)
    {
        $contentHtml = (string) $contentHtml;
        if (trim($contentHtml) === '') {
            return $headerTable;
        }
        return $headerTable . $contentHtml;
    }

    /**
     * 生成水印 SVG（作为每页的重复背景）
     *
     * 为什么用 SVG 背景而不是 DOM 元素：
     * 单个绝对定位的水印层只能盖住文档顶部，无法覆盖后续每一页；
     * 而 CSS background-image 在每个 .print-page 上重复平铺，
     * 无论分多少页、打印还是屏幕预览，水印都会如实铺满整页。
     *
     * 关于「复印无法复印」：
     * 水印取极低对比度的浅灰（#9a9a9a @ 12%~20% 透明度），
     * 并配合 print-color-adjust: exact 保证打印时不被浏览器剥离。
     * 复印机对低对比灰度的还原会明显衰减甚至丢失，因此复印件上水印会变淡或消失。
     * 这是提高仿制门槛的通行做法，不是密码学意义上的防伪，交付文档中已注明。
     *
     * @return string data-uri
     */
    private static function watermarkDataUri($biz = 'pb')
    {
        $text = ($biz === 'record')
            ? '记录 · 受控文件 · 禁止复印'
            : '生产批记录 · 受控文件 · 禁止复印';
        // 228x150 的单元，倾斜 -28 度后平铺，既不明显遮挡内容又能覆盖全页
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="228" height="150">'
            . '<g transform="translate(114,75) rotate(-28)" '
            . 'font-family="SimHei, Microsoft YaHei, sans-serif" font-size="15" '
            . 'font-weight="bold" fill="#9a9a9a" fill-opacity="0.13" '
            . 'text-anchor="middle" dominant-baseline="middle">'
            . '<text x="0" y="0">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</text>'
            . '</g></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /**
     * 文档头（含打印样式）
     *
     * @param string $biz pb|record
     * @return string
     */
    private static function docHead($biz = 'pb')
    {
        $title = ($biz === 'record') ? '记录打印' : '生产批记录打印';

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<title>' . $title . '</title>'
            . '<style>' . self::css($biz) . '</style></head><body>';
    }

    /**
     * 文档尾
     *
     * @return string
     */
    public static function docFootHtml()
    {
        return '</body></html>';
    }

    /**
     * 打印样式（受控打印 DocPrintPageService 复用同一套，保证两处版式一致）
     *
     * @return string
     */
    public static function cssHtml()
    {
        return self::css('pb');
    }

    /**
     * 打印样式
     *
     * @param string $biz pb|record，仅影响水印文字，版式完全一致
     * @return string
     */
    private static function css($biz = 'pb')
    {
        $wm = self::watermarkDataUri($biz);

        return '
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 0; background: #e9ecef;
            font-family: "SimSun", "Songti SC", serif; color: #000;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }
        .print-root { padding: 16px 0; margin-top: 52px; }

        /* 源内容：分页前在这里测量高度，分页完成后隐藏 */
        .source-content {
            width: 210mm; margin: 0 auto; padding: 16mm 14mm;
            background: #fff; font-size: 12pt; line-height: 1.7;
            position: absolute; left: -10000px; top: 0;
            visibility: hidden;
        }

        /* 每一页纸张 */
        .print-page {
            position: relative;
            width: 210mm; min-height: 297mm;
            margin: 0 auto 16px; padding: 16mm 14mm 20mm;
            background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.18);
            overflow: hidden;
        }

        /* 防伪水印：每页平铺，打印与屏幕都覆盖整页 */
        .print-page::before {
            content: "";
            position: absolute; inset: 0; z-index: 0;
            pointer-events: none;
            background-image: url("' . $wm . '");
            background-repeat: repeat;
            background-position: 0 0;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }

        /* 补打红色圆形徽章：贴在每页页眉右上角，压在正文之上。
           需求 4.3 明确要求「红色原型徽章」，因此这里是正圆 + 红色描边 + 红字，
           并用 print-color-adjust:exact 保证打印时不被浏览器剥离颜色。 */
        .reprint-badge {
            position: absolute; top: 7mm; right: 10mm; z-index: 3;
            display: inline-flex; align-items: center; justify-content: center;
            width: 20mm; height: 20mm; box-sizing: border-box;
            border: 2.5px solid #CC0E3A; border-radius: 50%;
            color: #CC0E3A; background: rgba(255, 255, 255, 0.9);
            font-family: "SimHei", "Microsoft YaHei", sans-serif;
            font-size: 12pt; font-weight: bold; letter-spacing: 1px;
            line-height: 1.1; text-align: center;
            -webkit-print-color-adjust: exact; print-color-adjust: exact;
        }

        /* 分页容器：超出这一高度的内容由前端脚本切到下一页 */
        .page-content { position: relative; z-index: 2; font-size: 12pt; line-height: 1.7; }
        .page-content table { width: 100%; border-collapse: collapse; }
        .page-content td, .page-content th { border: 1px solid #000; padding: 4px 6px; }
        .page-content img { max-width: 100%; }

        /* 记录打印三段：封面 / 记录页(重复 N 次) / 签批。
           每段由前端强制独占一页，这里只保证段内元素不溢出纸张宽度 */
        .rec-section img { max-width: 100%; height: auto !important; }
        .rec-section table { width: 100%; border-collapse: collapse; }
        .rec-section td, .rec-section th { border: 1px solid #000; padding: 4px 6px; }
        /* 已显式分页后，段内不再触发自动分页，避免多出空白页 */
        .page-content .rec-section { break-before: auto; page-break-before: auto; }
        /* 内容超出单页时按比例缩小，保证「封面 1 页 / 签批 1 页 / 每个记录页 1 页」 */
        .page-fit {
            transform-origin: top left;
            -webkit-transform-origin: top left;
        }

        /* 页眉表格：生产批记录特有信息 */
        .pb-header-table {
            width: 100%; border-collapse: collapse; margin-bottom: 10px;
            font-size: 11pt;
        }
        .pb-header-table th, .pb-header-table td {
            border: 1px solid #000; padding: 5px 8px;
        }
        .pb-header-table thead th {
            background: #f2f2f2; text-align: center; font-weight: bold; font-size: 12pt;
        }
        .pb-header-table .pb-label { width: 22%; text-align: right; color: #333; }
        .pb-header-table .pb-value { font-weight: bold; }

        /* 页脚：固定在本页底部 */
        .page-footer {
            position: absolute; left: 14mm; right: 14mm; bottom: 8mm;
            display: flex; align-items: center; justify-content: space-between;
            padding-top: 4px; border-top: 1px solid #999;
            font-size: 9pt; color: #333; z-index: 2;
        }
        .pf-left { flex: 0 0 auto; white-space: nowrap; }
        .pf-center { flex: 1; text-align: center; display: flex; flex-direction: column; align-items: center; }
        .pf-barcode { line-height: 0; }
        .pf-barcode svg { height: 80px; }
        .pf-barcode-text { font-family: monospace; font-size: 7pt; color: #333; letter-spacing: .3px; }
        .pf-right { flex: 0 0 auto; white-space: nowrap; }

        /* ===== 打印介质样式 ===== */
        @page { size: A4 portrait; margin: 0; }
        @media print {
            body { background: #fff; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .print-root { padding: 0; margin-top: 0; }
            .print-page {
                width: 210mm; min-height: 297mm; margin: 0; padding: 16mm 14mm 20mm;
                box-shadow: none; page-break-after: always; break-after: page;
            }
            .print-page:last-child { page-break-after: auto; break-after: auto; }
            /* 打印时确保水印底色被输出（部分浏览器默认不打印背景图） */
            .print-page::before {
                -webkit-print-color-adjust: exact; print-color-adjust: exact;
            }
            .no-print { display: none !important; }
        }

        /* 屏幕上的操作栏（打印时隐藏） */
        .print-toolbar {
            position: fixed; top: 0; left: 0; right: 0; height: 52px; z-index: 99;
            background: #fff; border-bottom: 1px solid #e6e6e6;
            display: flex; align-items: center; justify-content: space-between;
            padding: 0 20px; box-shadow: 0 2px 8px rgba(0,0,0,.08);
            font-family: -apple-system, "Microsoft YaHei", sans-serif;
        }
        .print-toolbar .pt-title { font-size: 14px; font-weight: 600; color: #333; }
        .print-toolbar .pt-actions { display: flex; gap: 10px; align-items: center; }
        .print-toolbar .pt-hint { font-size: 12px; color: #999; margin-right: 8px; }
        .pt-btn {
            padding: 7px 18px; border-radius: 6px; font-size: 13px; cursor: pointer;
            border: 1px solid #d9d9d9; background: #fff; color: #666;
        }
        .pt-btn:hover { border-color: #999; }
        .pt-btn.primary { background: #CC0E3A; border-color: #CC0E3A; color: #fff; }
        .pt-btn.primary:hover { background: #a00b2f; }
        .pt-btn:disabled { opacity: .6; cursor: not-allowed; }
        ';
    }
}
