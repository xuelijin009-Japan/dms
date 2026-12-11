<?php
namespace app\dms\service;

use think\Db;

/**
 * 记录管理业务服务
 *
 * 承载「记录管理」页面依赖的纯业务逻辑：文档下拉、编号生成、列表查询、
 * 增删改等。控制器只负责参数校验与响应封装。
 *
 * 数据口径：els_dms_record（本模块自行维护），每条记录关联一个 GxP 文档
 * 中类型为「记录表单」的文档，并按 WF202612020002 流程审批。
 *
 * Class RecordService
 * @package app\dms\service
 */
class RecordService
{
    /** 记录表名（不含前缀） */
    const TABLE = 'dms_record';

    /** GxP 文档表名（不含前缀） */
    const DOC_TABLE = 'dms_doc_draft';

    /**
     * 拼接带前缀的表名
     *
     * @param string $table 不含前缀的表名
     * @return string
     */
    public static function prefix($table)
    {
        $prefix = config('database.prefix');
        return ($prefix ? $prefix : '') . $table;
    }

    /**
     * 状态文案映射
     *
     * @return array
     */
    public static function statusMap()
    {
        return [
            RecordFlowService::STATUS_PENDING_REVIEW => '待审核',
            RecordFlowService::STATUS_REVIEWING      => '审核中',
            RecordFlowService::STATUS_PENDING_ISSUE  => '已审核待发放',
        ];
    }

    /**
     * 状态文案转换（未知状态原样返回，便于脏数据排查）
     *
     * @param string $status
     * @return string
     */
    public static function statusText($status)
    {
        $map = self::statusMap();
        return isset($map[$status]) ? $map[$status] : (string) $status;
    }

    /**
     * 记录编号：所选文档编号 + YYYYMM + 4 位流水号
     *
     * 流水号在「文档编号 + 年月」维度内独立递增，从 0001 开始。
     * 采用表内最大流水号 +1，并对并发/脏数据做顺延兜底。
     *
     * @param string $docCode   所选文档编号
     * @param string $yearMonth 年月，格式 YYYYMM；不传取当前月
     * @return string
     */
    public static function generateRecordNo($docCode, $yearMonth = '')
    {
        $docCode = trim((string) $docCode);
        if ($yearMonth === '') {
            $yearMonth = date('Ym');
        }

        $prefix = $docCode . $yearMonth;

        $maxNo = Db::name(self::TABLE)
            ->where('record_no', 'like', $prefix . '%')
            ->order('record_no desc')
            ->value('record_no');

        $serial = 1;
        if ($maxNo && strpos($maxNo, $prefix) === 0) {
            $tail = substr($maxNo, strlen($prefix));
            if ($tail !== '' && ctype_digit($tail)) {
                $serial = (int) $tail + 1;
            }
        }

        // 并发或历史脏数据情况下顺延到第一个未被占用的号
        for ($i = 0; $i < 10000; $i++) {
            $candidate = $prefix . str_pad((string) ($serial + $i), 4, '0', STR_PAD_LEFT);
            $exists = Db::name(self::TABLE)->where('record_no', $candidate)->count();
            if (!$exists) {
                return $candidate;
            }
        }

        return $prefix . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
    }

    /**
     * 记录名称下拉数据源：GxP 文档中类型为「记录表单」的文档
     *
     * 口径：doc_type = 'record'（记录表单），未删除。
     * 默认只取已生效（effective）的文档，避免选中还在起草中的表单；
     * 传 $onlyEffective = false 可放开，用于历史数据补录场景。
     *
     * @param string $keyword        按文档名称或编号模糊搜索
     * @param bool   $onlyEffective  是否只取已生效文档
     * @param int    $limit
     * @return array
     */
    public static function docOptions($keyword = '', $onlyEffective = true, $limit = 200)
    {
        $query = Db::name(self::DOC_TABLE)
            ->whereNull('delete_time')
            ->where('doc_type', 'record')
            ->where('doc_code', '<>', '');

        if ($onlyEffective) {
            $query->where('status', 'effective');
        }

        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->where('doc_name', 'like', '%' . $keyword . '%')
                  ->whereOr('doc_code', 'like', '%' . $keyword . '%');
            });
        }

        $rows = $query
            ->field('id, doc_code, doc_name, doc_version, category_name, status')
            ->order('update_time desc, id desc')
            ->limit($limit)
            ->select();

        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'id'            => (int) $r['id'],
                'doc_code'      => (string) $r['doc_code'],
                'doc_name'      => (string) $r['doc_name'],
                'doc_version'   => isset($r['doc_version']) ? (string) $r['doc_version'] : '',
                'category_name' => isset($r['category_name']) ? (string) $r['category_name'] : '',
                'status'        => (string) $r['status'],
            ];
        }

        return $list;
    }

    /**
     * 按ID取文档（仅限「记录表单」类型，防止伪造 doc_id 串到其他类型文档）
     *
     * @param int $docId
     * @return array|null
     */
    public static function findDoc($docId)
    {
        $docId = (int) $docId;
        if ($docId <= 0) {
            return null;
        }

        $doc = Db::name(self::DOC_TABLE)
            ->where('id', $docId)
            ->whereNull('delete_time')
            ->where('doc_type', 'record')
            ->find();

        return $doc ?: null;
    }

    /**
     * 发放对象下拉数据源（系统用户）
     *
     * 复用生产批记录的 userOptions 口径：els_tms_user 中启用且未删除的用户，
     * 关联部门带出部门名称，便于同名用户区分。
     *
     * @param string $keyword 按姓名 / 用户名 / 部门名模糊搜索
     * @param int    $limit
     * @return array
     */
    public static function userOptions($keyword = '', $limit = 100)
    {
        return ProductionBatchService::userOptions($keyword, $limit);
    }

    /**
     * 按ID取发放对象用户（校验存在且启用）
     *
     * @param int $userId
     * @return array|null
     */
    public static function findUser($userId)
    {
        return ProductionBatchService::findUser($userId);
    }

    /**
     * 解析发放对象：优先按用户ID，兼容历史纯文本
     *
     * 选择用户时以用户ID为准，姓名/部门由服务端回填，避免前端传脏值；
     * 同时保留 issue_target 冗余文本，供列表展示与关键词检索使用。
     *
     * @param array $data issue_target_id / issue_target
     * @param array $record 编辑场景的原记录（无则空数组）
     * @return array [id, name, text] 或 [error => string]
     */
    private static function resolveIssueTarget(array $data, array $record = [])
    {
        $hasIdField  = array_key_exists('issue_target_id', $data);
        $hasTextField = array_key_exists('issue_target', $data);

        $userId = $hasIdField ? (int) $data['issue_target_id'] : 0;
        if (!$hasIdField && !empty($record)) {
            $userId = isset($record['issue_target_id']) ? (int) $record['issue_target_id'] : 0;
        }

        // 选了系统用户：以用户表为准回填姓名，忽略前端传来的文本
        if ($userId > 0) {
            $user = self::findUser($userId);
            if (!$user) {
                return ['error' => '所选发放对象不存在或已被停用，请重新选择'];
            }
            $name = $user['real_name'] ?: $user['username'];

            return ['id' => $userId, 'name' => $name, 'text' => $name];
        }

        // 未选用户：兼容历史纯文本（无 ID 时有文本才保留）
        if ($hasTextField) {
            $text = trim((string) $data['issue_target']);
            return ['id' => 0, 'name' => '', 'text' => $text];
        }
        if (!empty($record)) {
            return [
                'id'   => 0,
                'name' => isset($record['issue_target_name']) ? (string) $record['issue_target_name'] : '',
                'text' => isset($record['issue_target']) ? (string) $record['issue_target'] : '',
            ];
        }

        return ['id' => 0, 'name' => '', 'text' => ''];
    }

    /**
     * 记录列表
     *
     * @param array $params keyword/status/date_from/date_to/page/limit
     * @return array
     */
    public static function getList(array $params = [])
    {
        $keyword  = isset($params['keyword']) ? trim((string) $params['keyword']) : '';
        $status   = isset($params['status']) ? trim((string) $params['status']) : '';
        $dateFrom = isset($params['date_from']) ? trim((string) $params['date_from']) : '';
        $dateTo   = isset($params['date_to']) ? trim((string) $params['date_to']) : '';
        $page     = isset($params['page']) ? max(1, (int) $params['page']) : 1;
        $limit    = isset($params['limit']) ? max(1, (int) $params['limit']) : 20;

        // 条件统一用闭包表达，count 与分页查询各自新建实例。
        // ThinkPHP 5.1 的 Query 在同一实例上先 count() 再 select() 会丢失
        // 已绑定的 where 条件（表现在「软删除的记录仍出现在列表里」「筛选无效」），
        // 因此绝对不能复用同一个 Query 对象。
        $buildQuery = function () use ($keyword, $status, $dateFrom, $dateTo) {
            $q = Db::name(self::TABLE)->whereNull('delete_time');

            if ($keyword !== '') {
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('record_no', 'like', '%' . $keyword . '%')
                        ->whereOr('record_name', 'like', '%' . $keyword . '%')
                        ->whereOr('issue_target', 'like', '%' . $keyword . '%')
                        ->whereOr('issue_target_name', 'like', '%' . $keyword . '%')
                        ->whereOr('create_user_name', 'like', '%' . $keyword . '%');
                });
            }

            if ($status !== '') {
                $q->where('status', $status);
            }

            if ($dateFrom !== '') {
                $q->where('create_time', '>=', $dateFrom . ' 00:00:00');
            }
            if ($dateTo !== '') {
                $q->where('create_time', '<=', $dateTo . ' 23:59:59');
            }

            return $q;
        };

        $total = (int) $buildQuery()->count();

        $rows = $buildQuery()
            ->order('id desc')
            ->page($page, $limit)
            ->select();

        $list = [];
        foreach ($rows as $r) {
            $list[] = self::formatRow($r);
        }

        return [
            'list'  => $list,
            'total' => (int) $total,
            'page'  => $page,
            'limit' => $limit,
        ];
    }

    /**
     * 列表行格式化（补状态文案与前端可用的操作标记）
     *
     * @param array $r
     * @return array
     */
    public static function formatRow(array $r)
    {
        $r['id']          = (int) $r['id'];
        $r['doc_id']      = (int) $r['doc_id'];
        $r['status']      = (string) $r['status'];
        $r['status_text'] = self::statusText($r['status']);
        $r['create_user_name'] = isset($r['create_user_name']) ? (string) $r['create_user_name'] : '';
        $r['issue_target']     = isset($r['issue_target']) ? (string) $r['issue_target'] : '';
        $r['issue_target_id']  = isset($r['issue_target_id']) ? (int) $r['issue_target_id'] : 0;
        $r['issue_target_name'] = isset($r['issue_target_name']) ? (string) $r['issue_target_name'] : '';

        // ===== 打印授权态（需求 005：申请打印 → 审批通过 → 打印 → 重置）=====
        $printStatus = isset($r['print_status']) && $r['print_status'] !== ''
            ? (string) $r['print_status'] : RecordPrintFlowService::PRINT_IDLE;
        $r['print_status'] = $printStatus;
        $r['print_status_text'] = RecordPrintFlowService::printStatusText($printStatus);
        $r['print_total'] = isset($r['print_total']) ? (int) $r['print_total'] : 0;
        $r['print_apply_user_name'] = isset($r['print_apply_user_name'])
            ? (string) $r['print_apply_user_name'] : '';
        $r['print_apply_time'] = isset($r['print_apply_time']) ? (string) $r['print_apply_time'] : '';
        $r['print_returned'] = isset($r['print_returned']) ? (int) $r['print_returned'] : 0;

        // ===== 补打授权态（需求 006：补打申请 → 审批通过 → 补打 → 重置）=====
        // 与打印授权相互独立：打完整份后仍可能因某页污损补打，两者互不消耗
        $reprintStatus = isset($r['reprint_status']) && $r['reprint_status'] !== ''
            ? (string) $r['reprint_status'] : RecordPrintFlowService::REPRINT_IDLE;
        $r['reprint_status'] = $reprintStatus;
        $r['reprint_status_text'] = RecordPrintFlowService::reprintStatusText($reprintStatus);
        $r['reprint_pages'] = isset($r['reprint_pages']) ? (string) $r['reprint_pages'] : '';
        $r['reprint_remark'] = isset($r['reprint_remark']) ? (string) $r['reprint_remark'] : '';
        $r['reprint_total'] = isset($r['reprint_total']) ? (int) $r['reprint_total'] : 0;
        $r['reprint_apply_user_name'] = isset($r['reprint_apply_user_name'])
            ? (string) $r['reprint_apply_user_name'] : '';
        $r['reprint_apply_time'] = isset($r['reprint_apply_time']) ? (string) $r['reprint_apply_time'] : '';
        $r['reprint_returned'] = isset($r['reprint_returned']) ? (int) $r['reprint_returned'] : 0;

        // 只有「已审核待发放」的记录才有打印资格：审核未通过的记录不具备打印效力
        $isIssuable = ($r['status'] === RecordFlowService::STATUS_PENDING_ISSUE);
        // 按钮文案由后端统一裁决，前端不再各写一套判断：
        //   待申请 / 申请被退回 → 「申请打印」
        //   申请审批中         → 「打印申请中」（禁点）
        //   已授权             → 「打印」
        $r['print_action'] = 'none';
        $r['print_action_text'] = '';
        if ($isIssuable) {
            if ($printStatus === RecordPrintFlowService::PRINT_AUTHORIZED) {
                $r['print_action'] = 'print';
                $r['print_action_text'] = '打印';
            } elseif ($printStatus === RecordPrintFlowService::PRINT_APPLYING) {
                $r['print_action'] = 'applying';
                $r['print_action_text'] = '打印申请中';
            } else {
                $r['print_action'] = 'apply';
                $r['print_action_text'] = '申请打印';
            }
        }

        // 补打按钮裁决（需求 006 第 1 / 4 / 5.1 条）：
        //   已审核待发放 + 补打待申请 → 「补打申请」
        //   补打申请审批中            → 「补打申请中」（禁点）
        //   补打已授权                → 「补打」
        // 补打完成后 reprint_status 回到 idle，按钮自然变回「补打申请」（需求 5.1 / 5.2）
        $r['reprint_action'] = 'none';
        $r['reprint_action_text'] = '';
        if ($isIssuable) {
            if ($reprintStatus === RecordPrintFlowService::REPRINT_AUTHORIZED) {
                $r['reprint_action'] = 'reprint';
                $r['reprint_action_text'] = '补打';
            } elseif ($reprintStatus === RecordPrintFlowService::REPRINT_APPLYING) {
                $r['reprint_action'] = 'applying';
                $r['reprint_action_text'] = '补打申请中';
            } else {
                $r['reprint_action'] = 'apply';
                $r['reprint_action_text'] = '补打申请';
            }
        }

        // 有打印或补打历史才显示「打印日志」，避免空日志入口干扰操作
        $r['can_view_print_log'] = ($r['print_total'] > 0 || $r['reprint_total'] > 0);


        // 操作按钮可见性由后端统一裁决，避免前端与状态机各写一套判断
        $isPending  = ($r['status'] === RecordFlowService::STATUS_PENDING_REVIEW);
        $isReviewing = ($r['status'] === RecordFlowService::STATUS_REVIEWING);
        $isIssuing  = ($r['status'] === RecordFlowService::STATUS_PENDING_ISSUE);

        $r['can_submit']  = $isPending;
        $r['can_edit']    = $isPending;
        $r['can_delete']  = $isPending;
        // 打印、回收为占位功能，后续开发；先只对「已审核待发放」置为可显示
        $r['can_print']   = $isIssuing;
        $r['can_recycle'] = $isIssuing;

        return $r;
    }

    /**
     * 按ID取记录（排除已软删除）
     *
     * @param int $id
     * @return array|null
     */
    public static function getById($id)
    {
        $id = (int) $id;
        if ($id <= 0) {
            return null;
        }

        $row = Db::name(self::TABLE)
            ->where('id', $id)
            ->whereNull('delete_time')
            ->find();

        return $row ?: null;
    }

    /**
     * 新增记录（创建后状态为「待审核」）
     *
     * @param array $data   doc_id / issue_target / remark
     * @param int   $userId
     * @param string $userName
     * @return array ['code'=>int, 'msg'=>string, 'data'=>array]
     */
    public static function create(array $data, $userId, $userName)
    {
        $docId = isset($data['doc_id']) ? (int) $data['doc_id'] : 0;
        if ($docId <= 0) {
            return ['code' => 400, 'msg' => '请选择记录名称'];
        }

        $doc = self::findDoc($docId);
        if (!$doc) {
            return ['code' => 404, 'msg' => '所选文档不存在或不是「记录表单」类型'];
        }
        if (trim((string) $doc['doc_code']) === '') {
            return ['code' => 400, 'msg' => '所选文档未配置文档编号，无法生成记录编号'];
        }

        $remark      = isset($data['remark']) ? trim((string) $data['remark']) : '';

        $target = self::resolveIssueTarget($data);
        if (isset($target['error'])) {
            return ['code' => 400, 'msg' => $target['error']];
        }
        $issueTargetId = (int) $target['id'];
        $issueTargetName = (string) $target['name'];
        $issueTarget = (string) $target['text'];
        // 未选用户但填了纯文本时，文本同时落到姓名字段，保证详情/列表回显一致
        if ($issueTargetId === 0 && $issueTargetName === '' && $issueTarget !== '') {
            $issueTargetName = $issueTarget;
        }

        if (mb_strlen($issueTarget, 'UTF-8') > 300) {
            return ['code' => 400, 'msg' => '发放对象不能超过300个字符'];
        }
        if (mb_strlen($remark, 'UTF-8') > 500) {
            return ['code' => 400, 'msg' => '备注不能超过500个字符'];
        }

        $now = date('Y-m-d H:i:s');

        // 编号生成与插入放在同一事务，配合唯一索引兜底并发重号
        Db::startTrans();
        try {
            $recordNo = self::generateRecordNo($doc['doc_code']);

            $id = Db::name(self::TABLE)->insertGetId([
                'record_no'      => $recordNo,
                'record_name'    => (string) $doc['doc_name'],
                'doc_id'         => $docId,
                'doc_code'       => (string) $doc['doc_code'],
                'doc_version'    => isset($doc['doc_version']) ? (string) $doc['doc_version'] : '',
                'category_name'  => isset($doc['category_name']) ? (string) $doc['category_name'] : '',
                'issue_target'   => $issueTarget,
                'issue_target_id'   => $issueTargetId,
                'issue_target_name' => $issueTargetName,
                'status'         => RecordFlowService::STATUS_PENDING_REVIEW,
                'workflow_code'  => RecordFlowService::DEFAULT_WORKFLOW_CODE,
                'create_user_id' => (int) $userId,
                'create_user_name' => (string) $userName,
                'remark'         => $remark,
                'create_time'    => $now,
                'update_time'    => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return ['code' => 500, 'msg' => '创建记录失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => '记录创建成功',
            'data' => ['id' => $id, 'record_no' => $recordNo],
        ];
    }

    /**
     * 编辑记录（仅「待审核」状态允许）
     *
     * 记录编号与来源文档创建后不可变更，避免审批留痕与编号规则被破坏。
     *
     * @param int   $id
     * @param array $data
     * @return array
     */
    public static function update($id, array $data)
    {
        $record = self::getById($id);
        if (!$record) {
            return ['code' => 404, 'msg' => '记录不存在或已删除'];
        }
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_REVIEW) {
            return ['code' => 400,
                'msg' => '当前状态（' . self::statusText($record['status']) . '）不允许编辑'];
        }

        $remark = isset($data['remark'])
            ? trim((string) $data['remark']) : (string) $record['remark'];

        $target = self::resolveIssueTarget($data, $record);
        if (isset($target['error'])) {
            return ['code' => 400, 'msg' => $target['error']];
        }
        $issueTarget = (string) $target['text'];
        $issueTargetId = (int) $target['id'];
        $issueTargetName = (string) $target['name'];
        if ($issueTargetId === 0 && $issueTargetName === '' && $issueTarget !== '') {
            $issueTargetName = $issueTarget;
        }

        if (mb_strlen($issueTarget, 'UTF-8') > 300) {
            return ['code' => 400, 'msg' => '发放对象不能超过300个字符'];
        }
        if (mb_strlen($remark, 'UTF-8') > 500) {
            return ['code' => 400, 'msg' => '备注不能超过500个字符'];
        }

        Db::name(self::TABLE)->where('id', (int) $id)->update([
            'issue_target'      => $issueTarget,
            'issue_target_id'   => $issueTargetId,
            'issue_target_name' => $issueTargetName,
            'remark'       => $remark,
            'update_time'  => date('Y-m-d H:i:s'),
        ]);

        return ['code' => 200, 'msg' => '保存成功'];
    }

    /**
     * 删除记录（软删除，仅「待审核」状态允许）
     *
     * @param int $id
     * @return array
     */
    public static function delete($id)
    {
        $record = self::getById($id);
        if (!$record) {
            return ['code' => 404, 'msg' => '记录不存在或已删除'];
        }
        if ($record['status'] !== RecordFlowService::STATUS_PENDING_REVIEW) {
            return ['code' => 400,
                'msg' => '当前状态（' . self::statusText($record['status']) . '）不允许删除，GMP 要求已进入审批的记录必须留痕'];
        }

        Db::name(self::TABLE)->where('id', (int) $id)->update([
            'delete_time' => date('Y-m-d H:i:s'),
            'update_time' => date('Y-m-d H:i:s'),
        ]);

        return ['code' => 200, 'msg' => '删除成功'];
    }
}
