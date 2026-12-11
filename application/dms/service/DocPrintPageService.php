<?php
namespace app\dms\service;

/**
 * 受控打印 · 文档打印页面渲染服务
 *
 * 与 PrintPageService（生产批记录）共用同一套打印介质规范，保证两个模块打印出来的
 * 页面「看起来是同一套受控文件」：
 *   · 版式一致    ：A4 纸张、同一组内边距、同一套正文/表格/页脚字号
 *   · 条形码一致  ：Code128-B（BarcodeService）+ 同一个前端分页/绘码脚本
 *                  （public/static3/js/production-batch-print.js）
 *   · 条码位置一致：每页页脚为正中间，左侧「页码：n / N」、右侧「打印时间」，
 *                  条码下方为明文，高度 80px
 *   · 页眉表格一致：顶部插入本次打印的身份信息表（文档编号/版本/受控状态/打印份次）
 *
 * 与批记录的区别只在「页眉表格的内容」和「条码文本」：
 *   批记录：PB{记录ID}-P{页码}[-R{补打序号}]
 *   文档  ：ELS-{文档ID}-P{页码}[-R{补打序号}]-C{份次}
 *           —— 份次保证同一文档的多份打印在扫码回收时能区分到具体某一份
 *
 * 为什么要自己渲染而不是沿用原来的浏览器打印当前页：
 * 原实现每份只在右上角打一个条码，且整篇正文不按纸张分页，
 * 打印结果会出现条码与正文错位、页脚缺失。改为与批记录一致的服务端排版 +
 * 前端按纸张高度分页，才能保证「每页都有条码、条码固定在页脚中央」。
 *
 * Class DocPrintPageService
 * @package app\dms\service
 */
class DocPrintPageService
{
    /**
     * 构建文档受控打印页 HTML
     *
     * @param array  $draft  文档数据（id / doc_code / doc_name / doc_version / category_name）
     * @param string $contentHtml 文档正文 HTML
     * @param array  $opt 支持：
     *   print_time   打印时间
     *   mode         print=受控打印 / reprint=补打
     *   copies       本次打印的份数（仅打印模式）
     *   copy_from    本次打印的起始份次（本次为该文档的第几份，1 起）
     *   barcodes     服务端已生成的逐份条形码（与份次一一对应）
     *   pages        补打页码数组，如 [2,5]
     *   reprint_seq  补打序号（用于条码区分）
     * @return string
     */
    public static function build(array $draft, $contentHtml, array $opt = [])
    {
        $docId     = isset($draft['id']) ? (int) $draft['id'] : 0;
        $printTime = isset($opt['print_time']) ? $opt['print_time'] : date('Y-m-d H:i:s');
        $mode      = isset($opt['mode']) ? $opt['mode'] : 'print';
        $isReprint = ($mode === 'reprint');

        $copies    = isset($opt['copies']) ? max(1, (int) $opt['copies']) : 1;
        $copyFrom  = isset($opt['copy_from']) ? max(1, (int) $opt['copy_from']) : 1;
        $barcodes  = isset($opt['barcodes']) && is_array($opt['barcodes']) ? array_values($opt['barcodes']) : [];
        $pages     = isset($opt['pages']) && is_array($opt['pages']) ? array_values($opt['pages']) : [];
        $reprintSeq = isset($opt['reprint_seq']) ? (int) $opt['reprint_seq'] : 0;

        // 补打件没有「份次」概念，条码文本由前端按页码 + 补打序号生成，
        // 因此单份即可；整份打印则一份一个打印根，份次写进条码。
        if ($isReprint) {
            $copies   = 1;
            $copyFrom = 1;
            $barcodes = [];
        }

        $headerTable = self::buildHeaderTable($draft, $mode, $copies, $copyFrom, $pages);
        $bodyContent = self::injectHeader($contentHtml, $headerTable);

        $html  = self::docHead($draft, $mode);
        $html .= self::toolbar($draft, $mode, $copies, $copyFrom, $pages);
        $html .= self::badgeTemplate($mode);

        // 每一份一个打印根：多份打印时同一份文档重复输出，互不干扰
        for ($i = 0; $i < $copies; $i++) {
            $copyNo   = $copyFrom + $i;
            $barcode  = isset($barcodes[$i]) ? (string) $barcodes[$i] : '';
            $html .= '<div class="print-root doc-print-root" data-copy="' . $copyNo . '"></div>';
            $html .= '<div id="sourceContent-' . $i . '" class="source-content doc-source"'
                . ' data-copy="' . $copyNo . '" data-barcode="' . htmlspecialchars($barcode, ENT_QUOTES, 'UTF-8') . '">'
                . $bodyContent . '</div>';
        }

        // 页脚模板：每页克隆一份，页码与条码由前端按页填充
        $html .= PrintPageService::footerTemplateHtml(
            isset($draft['doc_code']) ? $draft['doc_code'] : '',
            $printTime
        );
        $html .= self::configScript($draft, $docId, $mode, $copies, $copyFrom, $barcodes, $pages, $reprintSeq);
        $html .= PrintPageService::docFootHtml();

        return $html;
    }

    /**
     * 页眉表格：文档受控信息
     *
     * @param array  $draft
     * @param string $mode
     * @param int    $copies
     * @param int    $copyFrom
     * @param array  $pages
     * @return string
     */
    private static function buildHeaderTable(array $draft, $mode, $copies, $copyFrom, array $pages)
    {
        $esc = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };

        $docCode = isset($draft['doc_code']) ? $draft['doc_code'] : '';
        $docName = isset($draft['doc_name']) ? $draft['doc_name'] : '';
        $version = isset($draft['doc_version']) ? $draft['doc_version'] : '';
        $category = isset($draft['category_name']) ? $draft['category_name'] : '';

        // 份次区间：多份打印时展示「第 a~b 份」
        $copyText = ($copies > 1)
            ? ('第 ' . $copyFrom . '~' . ($copyFrom + $copies - 1) . ' 份')
            : ('第 ' . $copyFrom . ' 份');

        $html  = '<table class="pb-header-table doc-header-table">';
        $html .= '<thead><tr>';
        $html .= '<th colspan="2">受控文件</th>';
        $html .= '<th colspan="2">' . $esc($category !== '' ? $category : '文件打印') . '</th>';
        $html .= '</tr></thead><tbody>';
        $html .= '<tr>';
        $html .= '<td class="pb-label">文件名称</td>';
        $html .= '<td class="pb-value" colspan="3">' . $esc($docName) . '</td>';
        $html .= '</tr><tr>';
        $html .= '<td class="pb-label">文件编号</td>';
        $html .= '<td class="pb-value">' . $esc($docCode) . '</td>';
        $html .= '<td class="pb-label">版本号</td>';
        $html .= '<td class="pb-value">' . $esc($version) . '</td>';
        $html .= '</tr><tr>';
        $html .= '<td class="pb-label">' . ($mode === 'reprint' ? '补打页码' : '打印份次') . '</td>';
        $html .= '<td class="pb-value">'
            . ($mode === 'reprint'
                ? $esc(ProductionBatchFlowService::formatPageRange($pages))
                : $esc($copyText))
            . '</td>';
        $html .= '<td class="pb-label">文件状态</td>';
        $html .= '<td class="pb-value">' . ($mode === 'reprint' ? '补打件' : '受控发放') . '</td>';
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
     * 顶部工具栏（打印时自动隐藏）
     *
     * @param array  $draft
     * @param string $mode
     * @param int    $copies
     * @param int    $copyFrom
     * @param array  $pages
     * @return string
     */
    private static function toolbar(array $draft, $mode, $copies, $copyFrom, array $pages)
    {
        $esc = function ($v) {
            return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        };

        $isReprint = ($mode === 'reprint');
        $modeLabel = $isReprint ? '补打' : '打印';

        $title = $esc(isset($draft['doc_code']) ? $draft['doc_code'] : '')
            . ' · ' . $esc(isset($draft['doc_name']) ? $draft['doc_name'] : '')
            . ' · 版本 ' . $esc(isset($draft['doc_version']) ? $draft['doc_version'] : '');

        $copyInfo = '';
        if (!$isReprint) {
            $copyInfo = '<span class="pt-hint" style="color:#CC0E3A;font-weight:600;">本次打印 '
                . $copies . ' 份（第 ' . $copyFrom . '~' . ($copyFrom + $copies - 1) . ' 份）</span>';
        } elseif (!empty($pages)) {
            $copyInfo = '<span class="pt-hint" style="color:#CC0E3A;font-weight:600;">补打页码：'
                . $esc(ProductionBatchFlowService::formatPageRange($pages)) . '</span>';
        }

        $tip = $isReprint
            ? '补打后本次授权即失效，再次补打需重新申请'
            : '打印后本次受控份次即被占用，再次打印需重新提交打印申请';

        return '<div class="print-toolbar no-print' . ($isReprint ? ' is-reprint' : '') . '">'
            . '<div class="pt-title">受控文件' . $modeLabel . ' —— ' . $title . '</div>'
            . '<div class="pt-actions">'
            . $copyInfo
            . '<span class="pt-hint" id="pageHint">正在排版...</span>'
            . '<span class="pt-hint" id="printTip">' . $tip . '</span>'
            . '<button class="pt-btn" onclick="window.close()">关闭</button>'
            . '<button class="pt-btn primary" id="btnDoPrint" onclick="window.__pbPrintDo()">' . $modeLabel . '</button>'
            . '</div></div>';
    }

    /**
     * 补打红色徽章模板（每页右上角）
     *
     * @param string $mode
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
     * 前端配置：沿用批记录打印脚本，仅补充文档打印需要的额外字段
     *
     * @param array  $draft
     * @param int    $docId
     * @param string $mode
     * @param int    $copies
     * @param int    $copyFrom
     * @param array  $barcodes
     * @param array  $pages
     * @param int    $reprintSeq
     * @return string
     */
    private static function configScript(array $draft, $docId, $mode, $copies, $copyFrom, array $barcodes, array $pages, $reprintSeq)
    {
        $patterns = BarcodeService::patternsJson();
        $isReprint = ($mode === 'reprint');

        $cfg = json_encode([
            // printType 决定前端使用哪套条码文本与完成回调（pb=生产批记录 / doc=文档）
            'printType'  => 'doc',
            'recordId'   => (int) $docId,   // 沿用字段名，文档即其 draft_id
            'docId'      => (int) $docId,
            'recordNo'   => (string) (isset($draft['doc_code']) ? $draft['doc_code'] : ''),
            'mode'       => $isReprint ? 'reprint' : 'print',
            'pages'      => $isReprint ? array_values(array_map('intval', $pages)) : [],
            'reprintSeq' => $isReprint ? (int) $reprintSeq : 0,
            // 整份打印：份次与逐份条码由服务端给定，前端按下标取用
            'copyFrom'   => $isReprint ? 1 : (int) $copyFrom,
            'copies'     => $isReprint ? 1 : (int) $copies,
            'barcodes'   => $isReprint ? [] : array_values($barcodes),
            'finishUrl'  => $isReprint
                ? '/dms/doc_print/finish_reprint'
                : '/dms/doc_print/finish_print',
            'listUrl'    => '/dms/doc_print/index',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // 用文件修改时间做版本号，避免浏览器缓存旧脚本
        $jsFile = ROOT_PATH . 'public/static3/js/production-batch-print.js';
        $ver = file_exists($jsFile) ? (string) filemtime($jsFile) : '1';

        return '<script>window.__CODE128_PATTERNS__ = ' . $patterns . ';'
            . 'window.__PB_PRINT__ = ' . $cfg . ';</script>'
            . '<script src="/static3/js/production-batch-print.js?v=' . $ver . '"></script>';
    }

    /**
     * 文档头（样式直接复用批记录打印页，保证两处版式完全一致）
     *
     * @param array  $draft
     * @param string $mode
     * @return string
     */
    private static function docHead(array $draft, $mode)
    {
        $title = ($mode === 'reprint' ? '受控文件补打' : '受控文件打印')
            . ' - ' . (isset($draft['doc_code']) ? $draft['doc_code'] : '');

        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>'
            . '<style>' . PrintPageService::cssHtml() . '</style></head><body>';
    }
}
