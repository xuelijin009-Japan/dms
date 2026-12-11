<?php
namespace app\dms\service;

/**
 * Code128 条形码生成（纯 PHP，输出内嵌 SVG）
 *
 * 为什么自己实现而不引第三方库：
 * - 项目 vendor 里没有条码库，装 composer 包会牵动离线部署环境；
 * - 打印页需要在服务端一次渲染出完整 HTML（含条码），
 *   若用 JS 库还要等浏览器执行完才可打印，容易出现「点了打印条码还没画出来」。
 *
 * 采用 Code128-B 子集：可编码 ASCII 32~126，记录编号（数字/字母/连字符）
 * 与页码拼接后的字符串都在此范围内，足够使用。
 *
 * Class BarcodeService
 * @package app\dms\service
 */
class BarcodeService
{
    /**
     * Code128 字符表（值 0~106）
     * 每项为 6 位宽度序列，按 条/空 交替排列，从「条」开始。
     */
    private static $patterns = [
        '212222','222122','222221','121223','121322','131222','122213','122312',
        '132212','221213','221312','231212','112232','122132','122231','113222',
        '123122','123221','223211','221132','221231','213212','223112','312131',
        '311222','321122','321221','312212','322112','322211','212123','212321',
        '232121','111323','131123','131321','112313','132113','132311','211313',
        '231113','231311','112133','112331','132131','113123','113321','133121',
        '313121','211331','231131','213113','213311','213131','311123','311321',
        '331121','312113','312311','332111','314111','221411','431111','111224',
        '111422','121124','121421','141122','141221','112214','112412','122114',
        '122411','142112','142211','241211','221114','413111','241112','134111',
        '111242','121142','121241','114212','124112','124211','411212','421112',
        '421211','212141','214121','412121','111143','111341','131141','114113',
        '114311','411113','411311','113141','114131','311141','411131','211412',
        '211214','211232','2331112',
    ];

    /** 起始符 Code128-B */
    const START_B = 104;

    /** 终止符 */
    const STOP = 106;

    /**
     * 生成 Code128-B 的 SVG
     *
     * @param string $data        待编码内容（仅 ASCII 32~126）
     * @param int    $moduleWidth 单个模块宽度（px）
     * @param int    $height      条码高度（px）
     * @param bool   $showText    是否在条码下方显示明文
     * @return string SVG 标记
     */
    public static function svg($data, $moduleWidth = 2, $height = 48, $showText = true)
    {
        $data = (string) $data;

        // 过滤不可编码字符，避免生成错误条码
        $clean = '';
        $len = strlen($data);
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($data[$i]);
            if ($ord >= 32 && $ord <= 126) {
                $clean .= $data[$i];
            }
        }
        if ($clean === '') {
            return '';
        }

        // 1. 计算校验位：起始符 + 各字符值 × 位置权重
        $sum = self::START_B;
        $values = [];
        $clen = strlen($clean);
        for ($i = 0; $i < $clen; $i++) {
            $val = ord($clean[$i]) - 32;   // Code128-B: 值 = ASCII - 32
            $values[] = $val;
            $sum += $val * ($i + 1);
        }
        $checksum = $sum % 103;

        // 2. 组装完整码序列：起始符 + 数据 + 校验符 + 终止符
        $sequence = array_merge([self::START_B], $values, [$checksum], [self::STOP]);

        // 3. 逐模块画条：宽度序列奇数位为「条」，偶数位为「空」
        $rects = [];
        $x = 0;
        foreach ($sequence as $code) {
            $pattern = self::$patterns[$code];
            $plen = strlen($pattern);
            for ($i = 0; $i < $plen; $i++) {
                $w = (int) $pattern[$i] * $moduleWidth;
                if ($i % 2 === 0) {
                    // 条
                    $rects[] = '<rect x="' . $x . '" y="0" width="' . $w
                        . '" height="' . $height . '" fill="#000"/>';
                }
                $x += $w;
            }
        }

        $totalWidth = $x;
        $svgHeight = $showText ? ($height + 14) : $height;

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' . $totalWidth
            . '" height="' . $svgHeight . '" viewBox="0 0 ' . $totalWidth . ' ' . $svgHeight
            . '" shape-rendering="crispEdges">';
        // 白底：保证深色背景下扫描枪也能读到
        $svg .= '<rect x="0" y="0" width="' . $totalWidth . '" height="' . $svgHeight . '" fill="#fff"/>';
        $svg .= implode('', $rects);
        if ($showText) {
            $svg .= '<text x="' . ($totalWidth / 2) . '" y="' . ($height + 11)
                . '" font-family="monospace" font-size="10" text-anchor="middle" fill="#000">'
                . htmlspecialchars($clean, ENT_QUOTES, 'UTF-8') . '</text>';
        }
        $svg .= '</svg>';

        return $svg;
    }

    /**
     * 输出 Code128 宽度序列表的 JSON
     *
     * 打印页需要按页码在前端重绘条码，编码表必须与后端完全一致，
     * 因此由后端下发同一份表，避免前后端出现两套算法导致扫描结果不一致。
     *
     * @return string
     */
    public static function patternsJson()
    {
        return json_encode(self::$patterns);
    }

    /**
     * 生成页面条形码内容：记录编号 + 页码
     *
     * 需求约定「以记录编号+页码为基础生成条形码」，
     * 这里统一格式为 `记录编号-P页码`，既便于人读也便于扫描后拆分。
     *
     * @param string $recordNo
     * @param int    $page
     * @return string
     */
    public static function pageBarcodeText($recordNo, $page)
    {
        return trim((string) $recordNo) . '-P' . str_pad((string) (int) $page, 3, '0', STR_PAD_LEFT);
    }

    /**
     * 补打页条码：PB{记录ID}-P{页码}-R{补打序号}
     *
     * 补打件条码必须满足两点：
     *   1. 与原件条码（PB{记录ID}-P{页码}）不同；
     *   2. 同一页的多次补打条码各不相同 —— 靠 -R{seq} 区分，seq 为补打序号。
     *
     * @param int $recordId 记录ID
     * @param int $page     页码
     * @param int $seq      补打序号（第几次补打）
     * @return string
     */
    public static function reprintPageBarcodeText($recordId, $page, $seq)
    {
        return 'PB' . (int) $recordId . '-P' . str_pad((string) (int) $page, 3, '0', STR_PAD_LEFT)
            . '-R' . (int) $seq;
    }

    /**
     * 记录管理条码：RC{记录ID}-P{页码}
     *
     * 与受控打印、生产批记录的条码结构完全一致（同一 Code128-B 算法、
     * 同一「业务前缀 + 业务ID - P + 三位页码」格式），只是把业务前缀换成 RC，
     * 使三类受控件在扫码时能各自归位，不会互相串档。
     *
     * @param int $recordId 记录ID（els_dms_record.id）
     * @param int $page     页码（1 起）
     * @return string
     */
    public static function recordPageBarcodeText($recordId, $page)
    {
        return 'RC' . (int) $recordId . '-P' . str_pad((string) (int) $page, 3, '0', STR_PAD_LEFT);
    }

    /**
     * 记录补打条码：RC{记录ID}-P{页码}-R{补打版本}
     *
     * 需求 4.2 明确约定「补打的条形码 = 记录打印时的条形码 + R(补打版本)」，
     * 补打 1 次是 R1、补打 2 次是 R2，以此类推。因此这里不是另起一套格式，
     * 而是在 recordPageBarcodeText() 的结果后追加 -R{seq}：
     *   · 与原件条码同前缀，扫码后能直接归位到同一条记录；
     *   · -R{n} 保证同一页的多次补打条码各不相同，可逐件追溯。
     *
     * @param int $recordId 记录ID（els_dms_record.id）
     * @param int $page     页码（1 起，保留原文档页码）
     * @param int $seq      补打版本（第几次补打，1 起）
     * @return string
     */
    public static function recordReprintPageBarcodeText($recordId, $page, $seq)
    {
        $seq = (int) $seq;
        if ($seq < 1) {
            $seq = 1;
        }
        return self::recordPageBarcodeText($recordId, $page) . '-R' . $seq;
    }

    // ========================================================================
    // 受控文件（非批记录的普通文档）条码
    // ========================================================================

    /**
     * 文档受控打印条码：ELS-{文档ID}-P{页码}-C{份次}
     *
     * 与批记录 PB{ID}-P{页码} 同一结构，只把前缀换成 ELS 以区分业务对象，
     * 页码/份次都与原件区分开，便于扫码签收与回收时定位到具体某一份。
     *
     * @param int $docId  文档ID（els_dms_doc_draft.id）
     * @param int $page   页码（1 起）
     * @param int $copyNo 份次（该文档的第几份，1 起）
     * @return string
     */
    public static function docPageBarcodeText($docId, $page, $copyNo)
    {
        return 'ELS-' . (int) $docId . '-P' . str_pad((string) (int) $page, 3, '0', STR_PAD_LEFT)
            . '-C' . (int) $copyNo;
    }

    /**
     * 文档补打条码：ELS-{文档ID}-P{页码}-R{补打序号}
     *
     * 补打件没有份次，用 -R{seq} 与原件的 -C{n} 区分，
     * 同一页的多次补打也能互相区分。
     *
     * @param int $docId 文档ID
     * @param int $page  页码
     * @param int $seq   补打序号
     * @return string
     */
    public static function docReprintPageBarcodeText($docId, $page, $seq)
    {
        return 'ELS-' . (int) $docId . '-P' . str_pad((string) (int) $page, 3, '0', STR_PAD_LEFT)
            . '-R' . (int) $seq;
    }

    /**
     * 解析文档条码，返回 [页码, 份次, 补打序号, 错误信息]
     *
     * 兼容三种输入：
     *   1. 纯页码：3 / P3 / P003
     *   2. 打印件条码：ELS-{docId}-P{page}-C{copy}
     *   3. 补打件条码：ELS-{docId}-P{page}-R{seq}
     *
     * @param string $input    扫码/手输内容
     * @param int    $docId    当前文档ID（用于校验归属）
     * @return array [int $page, int $copyNo, int $reprintSeq, string $error]
     */
    public static function parseDocBarcode($input, $docId)
    {
        $input = trim((string) $input);
        if ($input === '') {
            return [0, 0, 0, '请输入条码或页码'];
        }

        // 1. 纯页码（不指定份次/补打序号）
        if (preg_match('/^P?(\d{1,4})$/i', $input, $m)) {
            return [(int) $m[1], 0, 0, ''];
        }

        // 2. 补打件：ELS-{docId}-P{page}-R{seq}
        if (preg_match('/^ELS-(\d+)-P(\d+)-R(\d+)$/i', $input, $m)) {
            if ((int) $docId > 0 && (int) $m[1] !== (int) $docId) {
                return [0, 0, 0, '条码对应的文件与当前文件不一致'];
            }
            return [(int) $m[2], 0, (int) $m[3], ''];
        }

        // 3. 打印件：ELS-{docId}-P{page}-C{copy}
        if (preg_match('/^ELS-(\d+)-P(\d+)-C(\d+)$/i', $input, $m)) {
            if ((int) $docId > 0 && (int) $m[1] !== (int) $docId) {
                return [0, 0, 0, '条码对应的文件与当前文件不一致'];
            }
            return [(int) $m[2], (int) $m[3], 0, ''];
        }

        // 4. 历史上受控打印写入的 ELS{YYYYMMDD}{0000xxxx} 台账条码：
        //    该格式不含页码，无法精确到某一页，明确告知而不是静默按第 1 页处理。
        if (preg_match('/^ELS(RP)?\d{8}\d{8}$/i', $input)) {
            return [0, 0, 0, '该条码为旧版台账条码（不含页码），请改用页脚条码或直接输入页码'];
        }

        return [0, 0, 0, '无法识别的条码格式'];
    }
}
