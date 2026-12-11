<?php
namespace app\dms\service;

use think\Db;

/**
 * 文档定期复审业务服务
 *
 * 需求链路（复审管理）：
 *   1) 文档分类（doc_category）中配置「复审规则」——是否需要定期复核 + 复核周期（天）；
 *   2) 已生效文档依据其「生效开始时间（expected_effect_date）+ 复核周期（review_cycle 天）」算出应复审日期；
 *   3) 应复审日期 <= 今天 的文档，即「到期待复审」，从 GxP 文档列表隐藏，转入「复审管理」列表，状态为待复审。
 *
 * 判断口径统一在这里实现，供「复审管理」列表与「GxP 文档列表隐藏」两处共用，
 * 保证两端的到期口径只有一处来源，不会走样。
 *
 * 表访问约定：
 *   · Db::name() 会自动补 els_ 前缀；
 *   · Db::table() 不会补前缀，因此完整表名使用 tn() 拼出 els_ 前缀。
 *
 * Class DocReviewService
 * @package app\dms\service
 */
class DocReviewService
{
    /** 文档起草主表（不含前缀） */
    const DOC_TABLE = 'dms_doc_draft';

    /** 文档分类定期复核规则表（不含前缀） */
    const REVIEW_RULE_TABLE = 'dms_doc_review_rule';

    /** 文件废止主表（不含前缀） */
    const ABOLISH_TABLE = 'dms_doc_abolish';

    /** 文档定期复审记录表（不含前缀） */
    const REVIEW_LOG_TABLE = 'dms_doc_review_log';

    /** 待复审状态标识 */
    const STATUS_PENDING_REVIEW = 'pending_review';

    /** 复审结论中文映射（与 DmsSignService::$reviewConclusionText 保持一致） */
    public static $conclusionText = [
        'continue' => '继续有效',
        'revise'   => '需要修订',
        'void'     => '建议作废',
    ];

    /**
     * 拼完整表名（含 els_ 前缀）
     *
     * @param string $table
     * @return string
     */
    private static function tn($table)
    {
        return 'els_' . $table;
    }

    /**
     * 已废止文件ID集合（同 GxP 文档列表口径）
     *
     * 已进入废止流程闭环（els_dms_doc_abolish.status = abolished）的文件，
     * 不再参与复审排队 —— 它走的是废止回收链路，不是复审链路。
     *
     * @return array
     */
    public static function abolishedDocIds()
    {
        try {
            $rows = Db::table(self::tn(self::ABOLISH_TABLE))
                ->where('status', 'abolished')
                ->whereNull('delete_time')
                ->column('draft_id');
        } catch (\Exception $e) {
            // 表尚未建立（功能未启用）时不影响
            return [];
        }
        return array_values(array_unique(array_filter(array_map('intval', $rows ?: []))));
    }

    /**
     * 到期待复审的文档ID集合
     *
     * 到期判断：DATE_ADD(生效开始时间, INTERVAL 复核周期 DAY) <= 今天（CURDATE）。
     * 基于文档分类中配置的复审规则（els_dms_doc_review_rule），
     * 仅 need_periodic_review = 1 且 review_cycle > 0 的分类下的生效文档参与。
     *
     * 从 GxP 文档列表隐藏与「复审管理」列表取数共用本方法，保证单一到期口径。
     *
     * @return array
     */
    public static function dueReviewDocIds()
    {
        try {
            $sql = 'SELECT d.id
                FROM ' . self::tn(self::DOC_TABLE) . ' d
                INNER JOIN ' . self::tn(self::REVIEW_RULE_TABLE) . ' r ON r.category_id = d.category_id
                WHERE d.status = \'effective\'
                  AND d.delete_time IS NULL
                  AND r.need_periodic_review = 1
                  AND r.review_cycle > 0
                  AND DATE_ADD(COALESCE(d.last_review_date, d.expected_effect_date), INTERVAL r.review_cycle DAY) <= CURDATE()';
            $rows = Db::query($sql);
        } catch (\Exception $e) {
            // 复审规则表不存在等异常：视为无到期文档，不阻断原列表
            return [];
        }

        $ids = [];
        foreach ($rows ?: [] as $r) {
            $n = (int) $r['id'];
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        $ids = array_values(array_unique($ids));

        // 排除已废止（废止链路优先于复审链路）
        $abolished = self::abolishedDocIds();
        if (!empty($abolished)) {
            $ids = array_values(array_diff($ids, $abolished));
        }

        return $ids;
    }

    /**
     * 待复审文档列表（分页 + 关键词）
     *
     * @param string $keyword 文件编号 / 名称 / 版本号
     * @param int    $page
     * @param int    $limit
     * @return array ['list' => [...], 'total' => int]
     */
    public static function getPendingList($keyword = '', $page = 1, $limit = 15)
    {
        $keyword = trim((string) $keyword);
        $page    = max(1, (int) $page);
        $limit   = max(1, (int) $limit);

        $dueIds = self::dueReviewDocIds();
        if (empty($dueIds)) {
            return ['list' => [], 'total' => 0];
        }

        $buildQuery = function () use ($dueIds, $keyword) {
            $query = Db::name(self::DOC_TABLE)
                ->where('status', 'effective')
                ->whereNull('delete_time')
                ->whereIn('id', $dueIds);

            if ($keyword !== '') {
                $query->where('doc_code|doc_name|doc_version', 'like', '%' . $keyword . '%');
            }
            return $query;
        };

        $total = $buildQuery()->count();

        $rawList = $buildQuery()
            ->field('id, doc_code, doc_name, doc_version, category_id, category_name, expected_effect_date, last_review_date')
            ->order('expected_effect_date asc, id asc')
            ->page($page, $limit)
            ->select();

        // 提取分类ID（兼容 array / Collection 两种结果集，避免直接 array_column 在 Collection 上失效）
        $categoryIds = [];
        foreach ($rawList ?: [] as $r) {
            if (isset($r['category_id'])) {
                $categoryIds[] = (int) $r['category_id'];
            }
        }
        $ruleMap = self::ruleMap($categoryIds);

        // 重新构造返回结构（不复用 &引用 修改，避免在 Collection 结果集上丢失新增字段），
        // 并附加 复核周期 / 应复审日期 / 状态，供前端列表与复审详情展示。
        $list = [];
        foreach ($rawList ?: [] as $r) {
            $catId = (int) $r['category_id'];
            $rule  = isset($ruleMap[$catId]) ? $ruleMap[$catId] : null;
            $cycle = $rule ? (int) $rule['review_cycle'] : 0;

            // 复核基准：优先用最近一次复审完成日，其次用生效开始时间
            $baseDate = (isset($r['last_review_date']) && $r['last_review_date'] !== '' && $r['last_review_date'] !== null)
                ? $r['last_review_date']
                : $r['expected_effect_date'];

            $list[] = [
                'id'                   => (int) $r['id'],
                'doc_code'             => isset($r['doc_code']) ? (string) $r['doc_code'] : '',
                'doc_name'             => isset($r['doc_name']) ? (string) $r['doc_name'] : '',
                'doc_version'          => isset($r['doc_version']) ? (string) $r['doc_version'] : '',
                'category_id'          => $catId,
                'category_name'        => isset($r['category_name']) ? (string) $r['category_name'] : '',
                'expected_effect_date' => isset($r['expected_effect_date']) ? (string) $r['expected_effect_date'] : '',
                'last_review_date'     => (isset($r['last_review_date']) && $r['last_review_date'] !== null) ? (string) $r['last_review_date'] : '',
                'review_cycle'         => $cycle,
                'due_date'             => self::calcDueDate($baseDate, $cycle),
                'status'               => self::STATUS_PENDING_REVIEW,
                'status_text'          => '待复审',
            ];
        }

        return ['list' => $list, 'total' => (int) $total];
    }

    /**
     * 分类ID => 复核规则 映射（仅取到期判断所需字段）
     *
     * @param array $categoryIds
     * @return array
     */
    private static function ruleMap(array $categoryIds)
    {
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', $categoryIds ?: []))));
        if (empty($categoryIds)) {
            return [];
        }
        try {
            $rows = Db::name(self::REVIEW_RULE_TABLE)
                ->whereIn('category_id', $categoryIds)
                ->field('category_id, need_periodic_review, review_cycle')
                ->select();
        } catch (\Exception $e) {
            return [];
        }
        $map = [];
        foreach ($rows ?: [] as $r) {
            $map[(int) $r['category_id']] = $r;
        }
        return $map;
    }

    /**
     * 计算应复审日期：生效开始时间 + 复核周期（天），输出 Y-m-d
     *
     * @param string $effectDate 生效开始时间
     * @param int    $reviewCycle 复核周期（天）
     * @return string
     */
    public static function calcDueDate($effectDate, $reviewCycle)
    {
        $effectDate  = trim((string) $effectDate);
        $reviewCycle = (int) $reviewCycle;
        if ($effectDate === '' || $reviewCycle <= 0) {
            return '';
        }
        $ts = strtotime($effectDate);
        if ($ts === false) {
            return '';
        }
        return date('Y-m-d', $ts + $reviewCycle * 86400);
    }

    /**
     * 某文档的历史复审记录（倒序）
     *
     * @param int $draftId
     * @return array
     */
    public static function reviewLogs($draftId)
    {
        try {
            $rows = Db::name(self::REVIEW_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        foreach ($rows ?: [] as $r) {
            $conclusion = isset($r['conclusion']) ? (string) $r['conclusion'] : '';
            $list[] = [
                'id'               => (int) $r['id'],
                'draft_id'         => (int) $r['draft_id'],
                'doc_code'         => isset($r['doc_code']) ? (string) $r['doc_code'] : '',
                'doc_name'         => isset($r['doc_name']) ? (string) $r['doc_name'] : '',
                'doc_version'      => isset($r['doc_version']) ? (string) $r['doc_version'] : '',
                'conclusion'       => $conclusion,
                'conclusion_text'  => isset(self::$conclusionText[$conclusion]) ? self::$conclusionText[$conclusion] : $conclusion,
                'opinion'          => isset($r['opinion']) ? (string) $r['opinion'] : '',
                'reviewer_name'    => isset($r['reviewer_name']) ? (string) $r['reviewer_name'] : '',
                'reviewer_title'   => isset($r['reviewer_title']) ? (string) $r['reviewer_title'] : '',
                'signature_no'     => isset($r['signature_no']) ? (string) $r['signature_no'] : '',
                'sign_time'        => isset($r['sign_time']) ? (string) $r['sign_time'] : '',
                'review_time'      => isset($r['review_time']) ? (string) $r['review_time'] : '',
                'next_review_date' => isset($r['next_review_date']) ? (string) $r['next_review_date'] : '',
            ];
        }
        return $list;
    }

    /**
     * 获取某分类的复审规则
     *
     * @param int $categoryId
     * @return array|null
     */
    public static function reviewRuleByCategory($categoryId)
    {
        try {
            return Db::name(self::REVIEW_RULE_TABLE)
                ->where('category_id', (int) $categoryId)
                ->find();
        } catch (\Exception $e) {
            return null;
        }
    }
}