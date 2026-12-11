<?php
namespace app\dms\service;

/**
 * 记录打印文档切分服务
 *
 * 需求（记录打印优化）：
 *   申请打印时填写的是「记录页页数」——指除封面页、签批页之外的记录页数量。
 *   例如填 10：封面页 1 页 + 记录页内容重复 10 次（各占 1 页）+ 签批页 1 页 = 共 12 页。
 *
 * 为什么需要切分：
 *   记录表单是一份完整的 GMP 模板，天然包含三段职责不同的内容——
 *     封面页：文件编号、版本、受控状态等身份信息，一份只该有 1 页；
 *     记录页：真正的填写区，按需打印 N 页供现场连续填写；
 *     签批页：起草/审核/批准的签名表，一份只该有 1 页。
 *   如果整份重复 N 次，就会出现 N 张封面和 N 页签批表，既浪费纸张也不符合受控文件规范。
 *
 * 识别策略（按文档内标题/标记自动识别，不要求文档改造）：
 *   1. 签批页：以含「签批记录」或独立「签批」标题的块为起点，直到正文结束；
 *   2. 封面页：以含「封面」标记的块为终点（该块本身属于封面），
 *      无任何标记时退化为「记录页之前的全部内容」；
 *   3. 记录页：封面与签批之间剩余的部分。
 *   任何一段缺失都不会报错，只是不重复该段——保证各种模板都能打印出来。
 *
 * 输出约定：
 *   split() 返回三段 HTML 片段，由 PrintPageService 以 data-record-multi 标记包住记录页，
 *   前端脚本按该标记把记录页内容重复打印 N 次，每份独占一页。
 *
 * Class RecordDocSplitService
 * @package app\dms\service
 */
class RecordDocSplitService
{
    /** 记录页最大页数（防止误填过大导致打印页数爆炸） */
    const MAX_RECORD_PAGES = 500;

    /** 默认记录页页数（未填写时按 1 页处理） */
    const DEFAULT_RECORD_PAGES = 1;

    /**
     * 把记录表单正文切分为「封面 / 记录页 / 签批」三段
     *
     * @param string $contentHtml 文档正文 HTML
     * @return array [
     *   'cover'   => 封面页 HTML（无封面时为空串）
     *   'records' => 记录页 HTML（应为空仅当文档没有记录区）
     *   'sign'    => 签批页 HTML（无签批时为空串）
     *   'has_cover' => bool
     *   'has_sign'  => bool
     * ]
     */
    public static function split($contentHtml)
    {
        $contentHtml = (string) $contentHtml;
        $empty = ['cover' => '', 'records' => '', 'sign' => '', 'has_cover' => false, 'has_sign' => false];

        if (trim($contentHtml) === '') {
            return $empty;
        }

        // 统一成「纯正文片段」：去掉 doctype/html/head/body 外壳与 <style>，
        // 否则文档自带样式会污染打印页版式（与原 buildRecordContentHtml 的处理口径一致）
        $html = self::stripShell($contentHtml);
        if (trim($html) === '') {
            return $empty;
        }

        list($doc, $root) = self::parse($html);
        if (!$root) {
            // 解析失败时退化成「全部当记录页」，至少能打印出来
            return ['cover' => '', 'records' => $html, 'sign' => '', 'has_cover' => false, 'has_sign' => false];
        }

        // 1. 收集顶层块并判定每个块的所属段
        $blocks = [];
        foreach ($root->childNodes as $node) {
            if ($node->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }
            $blocks[] = [
                'node' => $node,
                'text' => trim(preg_replace('/\s+/u', ' ', $node->textContent)),
            ];
        }
        if (empty($blocks)) {
            return ['cover' => '', 'records' => $html, 'sign' => '', 'has_cover' => false, 'has_sign' => false];
        }

        // 2. 定位签批页起点：优先「签批记录」，其次独立出现「签批」
        $signStart = -1;
        foreach ($blocks as $i => $b) {
            if (mb_strpos($b['text'], '签批记录', 0, 'UTF-8') !== false) {
                $signStart = $i;
                break;
            }
        }
        if ($signStart < 0) {
            foreach ($blocks as $i => $b) {
                $t = $b['text'];
                // 「签批」只能作为标题出现：文本很短且就是这个词，避免误命中正文里的「签批日期」
                if ($t !== '' && mb_strlen($t, 'UTF-8') <= 10
                    && mb_strpos($t, '签批', 0, 'UTF-8') !== false) {
                    $signStart = $i;
                    break;
                }
            }
        }

        // 3. 定位封面结束位置：含「封面」标记的块（该块本身属于封面）
        $coverEnd = -1;
        $limit = ($signStart >= 0) ? $signStart - 1 : count($blocks) - 1;
        for ($i = 0; $i <= $limit; $i++) {
            if (mb_strpos($blocks[$i]['text'], '封面', 0, 'UTF-8') !== false) {
                $coverEnd = $i;
            }
        }

        // 4. 无封面标记时：把签批之前出现「文件控制信息」抬头的位置视作封面结束。
        //    退化策略要保守——宁可把记录页保留下来，也不能把填写区误判成封面删掉，
        //    因此这里只在能明确看到这类抬头时才识别为封面。
        if ($coverEnd < 0 && $signStart > 0) {
            for ($i = 0; $i < $signStart; $i++) {
                if (mb_strpos($blocks[$i]['text'], '文件控制信息', 0, 'UTF-8') !== false) {
                    $coverEnd = $i;
                    break;
                }
            }
        }

        // 5. 按边界拼装三段。
        //    记录表单内嵌的签名图是超长 base64，libxml 序列化时会因 MAX_URI_LENGTH
        //    限制报「Memory allocation failed」并把整块 HTML 吞成空串。
        //    这里先把 base64 换成短占位符，序列化后再还原，既不丢内容也不会告警。
        $coverHtml   = '';
        $recordsHtml = '';
        $signHtml    = '';

        // 若封面区间吃掉了整个可切分区间，说明判定不可靠，放弃切封面
        if ($coverEnd >= $limit) {
            $coverEnd = -1;
        }

        for ($i = 0, $n = count($blocks); $i < $n; $i++) {
            $chunk = $doc->saveHTML($blocks[$i]['node']);

            if ($coverEnd >= 0 && $i <= $coverEnd) {
                $coverHtml .= $chunk;
                continue;
            }
            if ($signStart >= 0 && $i >= $signStart) {
                $signHtml .= $chunk;
                continue;
            }
            $recordsHtml .= $chunk;
        }

        // 还原占位符
        $coverHtml   = self::restoreImages($coverHtml);
        $recordsHtml = self::restoreImages($recordsHtml);
        $signHtml    = self::restoreImages($signHtml);

        // 6. 兜底：没有记录页时把封面内容当记录页，避免打印出空白页
        if (trim($recordsHtml) === '' && trim($coverHtml) !== '') {
            $recordsHtml = $coverHtml;
            $coverHtml = '';
        }

        return [
            'cover'     => $coverHtml,
            'records'   => $recordsHtml,
            'sign'      => $signHtml,
            'has_cover' => trim($coverHtml) !== '',
            'has_sign'  => trim($signHtml) !== '',
        ];
    }

    /** 内嵌图片占位符前缀（仅字母数字下划线，不会被 HTML 转义） */
    const IMG_PLACEHOLDER = '__DMS_B64_IMG_';

    /** 本次解析提取出的 base64 图片，供 restoreImages 还原 */
    private static $imageStore = [];

    /**
     * 把超长 base64 图片替换为短占位符
     *
     * libxml 会把 img/@src 的值当 URI 处理，超过 MAX_URI_LENGTH 就直接吞掉引用，
     * 序列化时该节点内容也随之丢失。占位符刻意保持「短 + 纯字母数字 + 无冒号」，
     * 既不会触发长度限制，也不会被当成带协议的 URI 而改写。
     *
     * @param string $html
     * @return string
     */
    private static function maskImages($html)
    {
        self::$imageStore = [];
        $html = (string) $html;

        // 不用正则：base64 动辄 1MB 以上，PCRE 会触及回溯上限而静默返回 null，
        // 导致占位失败、libxml 又把整块 HTML 吞掉。这里按引号边界做线性扫描。
        $out  = '';
        $pos  = 0;
        $len  = strlen($html);
        $needle = 'data:image/';

        while ($pos < $len) {
            $start = strpos($html, $needle, $pos);
            if ($start === false) {
                $out .= substr($html, $pos);
                break;
            }

            // 往前走，取到该属性值的结束引号为止
            $quotePos = strrpos(substr($html, $pos, $start - $pos), '"');
            $quote = ($quotePos === false) ? '"' : '"';
            $end = strpos($html, $quote, $start);

            if ($end === false) {
                // 没找到结束引号：不是完整属性值，原样保留剩余内容
                $out .= substr($html, $pos);
                break;
            }

            $dataUri = substr($html, $start, $end - $start);
            $idx = count(self::$imageStore);
            self::$imageStore[$idx] = $dataUri;

            $out .= substr($html, $pos, $start - $pos) . self::IMG_PLACEHOLDER . $idx;
            $pos = $end;
        }

        return $out;
    }

    /**
     * 还原占位符为原始 base64 图片
     *
     * @param string $html
     * @return string
     */
    private static function restoreImages($html)
    {
        $html = (string) $html;
        if (empty(self::$imageStore)) {
            return $html;
        }

        foreach (self::$imageStore as $idx => $dataUri) {
            $html = str_replace(self::IMG_PLACEHOLDER . $idx, $dataUri, $html);
        }

        return $html;
    }

    /**
     * 规整并校验记录页页数
     *
     * @param mixed $pages
     * @return int 1~MAX_RECORD_PAGES
     */
    public static function normalizePages($pages)
    {
        $n = (int) $pages;
        if ($n <= 0) {
            return self::DEFAULT_RECORD_PAGES;
        }
        if ($n > self::MAX_RECORD_PAGES) {
            return self::MAX_RECORD_PAGES;
        }
        return $n;
    }

    /**
     * 本次打印的总页数 = 封面页(0/1) + 记录页 N + 签批页(0/1)
     *
     * @param array $split
     * @param int   $recordPages
     * @return int
     */
    public static function totalPages(array $split, $recordPages)
    {
        $n = self::normalizePages($recordPages);
        $total = $n;
        if (!empty($split['has_cover'])) {
            $total += 1;
        }
        if (!empty($split['has_sign'])) {
            $total += 1;
        }
        return $total;
    }

    /**
     * 去掉 HTML 外壳与样式，只保留正文片段
     *
     * @param string $html
     * @return string
     */
    private static function stripShell($html)
    {
        $html = preg_replace('/<script[^>]*>.*?<\/script>/is', '', (string) $html);
        $html = preg_replace('/<style[^>]*>.*?<\/style>/is', '', $html);
        $html = preg_replace('/<!DOCTYPE[^>]*>/i', '', $html);

        if (preg_match('/<body[^>]*>(.*?)<\/body>/is', $html, $m)) {
            $html = $m[1];
        }
        $html = preg_replace('/<\/?html[^>]*>/i', '', $html);
        $html = preg_replace('/<\/?body[^>]*>/i', '', $html);
        $html = preg_replace('/<head[^>]*>.*?<\/head>/is', '', $html);
        $html = preg_replace('/<meta[^>]*>/i', '', $html);
        $html = preg_replace('/<title[^>]*>.*?<\/title>/is', '', $html);

        return trim($html);
    }

    /**
     * 解析 HTML 片段为 DOM，返回 [doc, root]
     *
     * @param string $html
     * @return array
     */
    private static function parse($html)
    {
        // 超长 base64 图片会让 libxml 触发 MAX_URI_LENGTH 限制，
        // 序列化时直接丢掉整块 HTML，因此解析前必须先换成短占位符
        $masked = self::maskImages($html);

        $doc = new \DOMDocument();
        // 记录表单常含未闭合标签，容错解析即可，不能让警告打断打印
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="__record_root__">' . $masked . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return [$doc, $doc->getElementById('__record_root__')];
    }
}
