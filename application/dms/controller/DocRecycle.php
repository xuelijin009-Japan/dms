<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\BarcodeService;

/**
 * 文件回收控制器（受控文件纸质副本回收）
 *
 * 与「记录回收」保持同一形态（需求 007 口径）：
 *   · 列表给出应回收 / 已回收 / 待回收份数，并可看出是否已完成
 *   · 点击「回收」打开模态窗口，展示需回收份数、待回收份数、已回收页码/份次
 *   · 扫码或手动输入条码/页码，逐份逐页完成回收
 *   · 没有签收（发放）记录时提示「该文件无签收记录」
 *   · 全部回收完成时给出完成态
 *
 * 回收对象 = 实际已打印发放的纸质副本（els_dms_doc_print_log），
 * 而不是配置里的「应发份数」—— 只按真正打印出去的份数回收，
 * 避免文件还没打印就被要求回收不存在的实物。
 *
 * 该类受控文件、记录管理、生产批记录三类受控件分表存放，互不串档：
 *   文件       ELS-{文档ID}-P{页码}-C{份次}    els_dms_doc_recycle_log
 *   记录管理   RC{记录ID}-P{页码}              els_dms_record_recycle_log
 *   批记录     PB{记录ID}-P{页码}              els_dms_production_batch_recycle_log
 *
 * Class DocRecycle
 * @package app\dms\controller
 */
class DocRecycle extends Base
{
    /** 文件回收日志表（不含前缀） */
    const RECYCLE_LOG_TABLE = 'dms_doc_recycle_log';

    /** 文件签收日志表（不含前缀） */
    const SIGN_LOG_TABLE = 'dms_doc_sign_log';

    /** 电子签名业务类型：受控文件签收 */
    const SIGN_BIZ_RECEIVE = 'document_receive';

    /** 签名密钥盐（与 DmsSignService / ScanReceiveService 保持一致） */
    const SIGN_SALT = 'XDMS::GMP::SIGN::V1';

    /** 文件发放台账表（不含前缀） */
    const PRINT_LOG_TABLE = 'dms_doc_print_log';

    /** 文件销毁日志表（不含前缀） */
    const DESTROY_LOG_TABLE = 'dms_doc_destroy_log';

    /** 纸质档案归档记录表（不含前缀） */
    const ARCHIVE_LOG_TABLE = 'dms_doc_archive_log';

    /** 档案盒表（不含前缀） */
    const ARCHIVE_BOX_TABLE = 'dms_archive_box';

    /** 档案盒 ↔ 文档分类关联表（不含前缀） */
    const ARCHIVE_BOX_CATEGORY_TABLE = 'dms_archive_box_category';

    /**
     * 文件回收列表页
     */
    public function index()
    {
        return $this->fetch('doc_recycle/index');
    }

    /**
     * 文件回收列表（文档聚合 + 回收进度）
     *
     * 数据来源：已生效且配置了纸质发放部门的文档，
     * 回收对象按实际打印台账统计（打印出去多少份就回收多少份）。
     *
     * GET /dms/doc_recycle/getList?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->whereNotNull('paper_dept_list')
            ->where('paper_dept_list', '<>', '');

        if ($keyword !== '') {
            $query->where('doc_code|doc_name|doc_version', 'like', '%' . $keyword . '%');
        }

        // 同时带上「废止流程待回收」的文件：
        // 这类文件已不在 GxP 列表口径内，但纸质副本仍必须回收，
        // 回收记录与本站共用同一张日志表，因此要在本模块里同样看得到、收得完。
        $abolishRows = $this->abolishPendingDocs();
        $byId = [];
        foreach ($abolishRows as $ar) {
            if ($keyword !== '' && stripos($ar['doc_code'] . ' ' . $ar['doc_name'], $keyword) === false) {
                continue;
            }
            $byId[(int) $ar['draft_id']] = $ar;
        }

        $drafts = $query->order('id desc')
            ->field('id, doc_code, doc_name, doc_version, paper_dept_list, category_id, category_name')
            ->select();

        // 废止待回收但主查询里已取不到的文件（例如 paper_dept_list 为空）补进来
        $existIds = [];
        foreach ($drafts ?: [] as $d) {
            $existIds[(int) $d['id']] = true;
        }
        foreach ($byId as $draftId => $ar) {
            if (isset($existIds[$draftId])) {
                continue;
            }
            $drafts[] = [
                'id'              => $draftId,
                'doc_code'        => $ar['doc_code'],
                'doc_name'        => $ar['doc_name'],
                'doc_version'     => $ar['doc_version'],
                'paper_dept_list' => '',
            ];
        }

        $rows = [];
        foreach ($drafts ?: [] as $d) {
            $draftId = (int) $d['id'];
            $inAbolish = isset($byId[$draftId]);

            // 应发放份数 = 配置中所有分发部门份数之和
            $shouldIssue = 0;
            $list = json_decode((string) $d['paper_dept_list'], true);
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (!empty($item['dept_id'])) {
                        $shouldIssue += isset($item['copies']) ? (int) $item['copies'] : 0;
                    }
                }
            }
            if ($shouldIssue <= 0 && !$inAbolish) {
                continue;
            }

            // 实际发生的签收 / 回收概览
            $info = $this->buildRecycleInfo($draftId);
            $signedCount = count($this->safeColumn(self::SIGN_LOG_TABLE, 'draft_id', $draftId, 'barcode'));
            $issuedCount = count($this->filterValidBarcodes(
                $this->safeColumn(self::PRINT_LOG_TABLE, 'draft_id', $draftId, 'barcode')
            ));

            // 废止流程中的文件：不展示「签收」入口（已不允许再签收），只保留回收
            $abolishInfo = $inAbolish ? $byId[$draftId] : null;

            // 销毁状态：以「是否实际打印过」为准（无纸件就无需销毁），
            // 且若存在签收记录，还要求纸质副本已全部回收，避免账实不符。
            $destroyLog = $this->getDestroyLog($draftId);
            $printInfo  = $this->buildPrintInfo($draftId);
            $canDestroy = $printInfo['printed']
                && !$destroyLog
                && (!$info['has_sign'] || $info['all_done']);

            // 归档状态：归档对象是「已回收的纸质副本」，
            // 因此只有回收完成后才谈得上归档；已归档份数用于按钮置灰与进度展示。
            $archivedCnt = count($this->archivedBarcodes($draftId));
            $recycledCnt = (int) $info['recycled_count'];
            $canArchive  = $recycledCnt > 0 && $archivedCnt < $recycledCnt;
            $allArchived = $recycledCnt > 0 && $archivedCnt >= $recycledCnt;
            $archiveBoxInfo = $this->firstArchiveBox($draftId);

            $rows[] = [
                'draft_id'        => $draftId,
                'doc_code'        => $d['doc_code'] ?: '',
                'doc_name'        => $d['doc_name'] ?: '',
                'doc_version'     => $d['doc_version'] ?: '',
                'category_id'     => isset($d['category_id']) ? (int) $d['category_id'] : 0,
                'category_name'   => isset($d['category_name']) ? (string) $d['category_name'] : '',
                'should_issue'    => $shouldIssue,               // 应发放份数（配置）
                'issued_count'    => $issuedCount,               // 已打印发放份数
                'signed_count'    => $signedCount,               // 已签收份数
                'total_count'     => $info['total_count'],       // 需回收份数（= 已签收）
                'recycled_count'  => $info['recycled_count'],    // 已回收份数
                'pending_count'   => $info['pending_count'],     // 待回收份数
                'has_sign'        => $info['has_sign'],          // 是否有签收记录
                'all_done'        => $info['all_done'],          // 是否全部回收完成
                // 归档：仅「已回收」的纸件可归档
                'archived_count'  => $archivedCnt,               // 已归档份数
                'can_archive'     => $canArchive ? 1 : 0,        // 是否显示「归档」按钮
                'all_archived'    => $allArchived ? 1 : 0,       // 是否已全部归档
                'archive_box_no'  => $archiveBoxInfo['box_no'],
                'archive_box_name'=> $archiveBoxInfo['box_name'],
                'archive_time'    => $archiveBoxInfo['archive_time'],
                // 销毁：已打印即可销毁（无纸件则不出现）；记录一旦写入即长期留档
                'is_destroyed'    => $destroyLog ? 1 : 0,
                'can_destroy'     => $canDestroy ? 1 : 0,
                'print_count'     => $printInfo['print_count'],   // 已打印份数
                'last_print_time' => $printInfo['last_print_time'],
                'destroy_time'    => $destroyLog ? (string) $destroyLog['destroy_time'] : '',
                'destroy_user_name' => $destroyLog ? (string) $destroyLog['destroy_user_name'] : '',
                // 来源标记：废止流程带出的回收对象
                'source'          => $inAbolish ? 'abolish' : 'normal',
                'source_text'     => $inAbolish ? '废止回收' : '-',
                'abolish_id'      => $abolishInfo ? (int) $abolishInfo['abolish_id'] : 0,
                'abolish_no'      => $abolishInfo ? (string) $abolishInfo['abolish_no'] : '',
                'abolish_status'  => $abolishInfo ? (string) $abolishInfo['status'] : '',
                'can_sign'        => $inAbolish ? 0 : 1,         // 废止文件不允许再签收
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $rows]);
    }

    /**
     * 废止流程中「待回收」的文件（批量）
     *
     * @return array
     */
    private function abolishPendingDocs()
    {
        try {
            $rows = Db::name('dms_doc_abolish')
                ->where('status', 'pending_recycle')
                ->whereNull('delete_time')
                ->field('id, abolish_no, draft_id, doc_code, doc_name, doc_version, status')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'abolish_id' => (int) $r['id'],
                'abolish_no' => (string) $r['abolish_no'],
                'draft_id'   => (int) $r['draft_id'],
                'doc_code'   => (string) $r['doc_code'],
                'doc_name'   => (string) $r['doc_name'],
                'doc_version'=> (string) $r['doc_version'],
                'status'     => (string) $r['status'],
            ];
        }
        return $list;
    }

    /**
     * 带前缀表名
     *
     * @param string $table
     * @return string
     */
    private function prefix($table)
    {
        // ThinkPHP5 的 Db::table() 不会自动补表前缀，必须传入完整表名
        if (!$prefix) {
            $prefix = 'els_';
        }
        return $prefix . $table;
    }

    /**
     * 回收概览（需求 1.1 / 1.3 / 2）
     *
     * GET /dms/doc_recycle/recycleInfo?draft_id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function recycleInfo(Request $request)
    {
        $draftId = (int) $request->param('draft_id', 0, 'intval');
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_version')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        $info = $this->buildRecycleInfo($draftId);
        $destroyLog = $this->getDestroyLog($draftId);
        $printInfo  = $this->buildPrintInfo($draftId);
        $canDestroy = $printInfo['printed']
            && !$destroyLog
            && (!$info['has_sign'] || $info['all_done']);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => array_merge($info, [
                'record' => [
                    'id'          => (int) $draft['id'],
                    'doc_code'    => $draft['doc_code'] ?: '',
                    'doc_name'    => $draft['doc_name'] ?: '',
                    'doc_version' => $draft['doc_version'] ?: '',
                ],
                'is_destroyed'      => $destroyLog ? 1 : 0,
                'can_destroy'       => $canDestroy ? 1 : 0,
                'print_count'       => $printInfo['print_count'],
                'last_print_time'   => $printInfo['last_print_time'],
                'destroy_time'      => $destroyLog ? (string) $destroyLog['destroy_time'] : '',
                'destroy_user_name' => $destroyLog ? (string) $destroyLog['destroy_user_name'] : '',
                'recycle_logs' => $this->recycleLogs($draftId),
                'sign_logs'    => $this->signLogs($draftId),
                'issue_logs'   => $this->issueLogs($draftId),
            ]),
        ]);
    }

    /**
     * 已签收明细（倒序，序号递减）
     *
     * 对应记录回收里的「签收记录」分节，让用户知道哪些份次已签收、可被回收。
     *
     * @param int $draftId
     * @return array
     */
    private function signLogs($draftId)
    {
        try {
            $rows = Db::name(self::SIGN_LOG_TABLE)
                ->alias('s')
                ->join('xdms_signature sig', 's.signature_id = sig.id', 'LEFT')
                ->where('s.draft_id', (int) $draftId)
                ->order('s.id desc')
                ->field('s.id, s.barcode, s.page_no, s.copy_no, s.signer_name, s.sign_time, sig.signature_no')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'           => (int) $r['id'],
                'seq'          => $seq--,
                'page_no'      => (int) $r['page_no'],
                'copy_no'      => (int) $r['copy_no'],
                'signer_name'  => $r['signer_name'] ?: '',
                'sign_time'    => $r['sign_time'] ?: '',
                'barcode'      => $r['barcode'] ?: '',
                'signature_no' => isset($r['signature_no']) ? (string) $r['signature_no'] : '',
            ];
        }
        return $list;
    }

    /**
     * 逐份逐页回收（需求 1.2）
     *
     * 兼容输入：
     *   1. 纯页码：3 / P3 / P003（回收该页任一未回收份次）
     *   2. 打印件条码：ELS-{文档ID}-P{页码}-C{份次}
     *   3. 补打件条码：ELS-{文档ID}-P{页码}-R{补打序号}
     *
     * POST /dms/doc_recycle/recycle { draft_id, barcode }
     * @param Request $request
     * @return \think\response\Json
     */
    public function recycle(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = (int) $request->param('draft_id', 0, 'intval');
        $barcode = trim((string) $request->param('barcode', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码 / 页码']);
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        // 需求 1.3：没有发放记录就没有可回收的实物
        $info = $this->buildRecycleInfo($draftId);
        if (!$info['has_sign']) {
            return json(['code' => 400, 'msg' => '该文件无签收记录，无法回收']);
        }

        list($pageNo, $copyNo, $reprintSeq, $err) = $this->parseInput($barcode, $draftId);
        if ($err !== '') {
            return json(['code' => 400, 'msg' => $err]);
        }

        $userId   = $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        return json($this->recycleOne($draftId, $draft['doc_code'], $pageNo, $copyNo, $reprintSeq, $userId, $userName));
    }

    /**
     * 纸质文件销毁（文件回收完成后，纸质原件销毁登记）
     *
     * 前置条件：该文件必须已「全部回收完成」（pending_count = 0 且存在签收记录），
     * 未回收完就销毁等于纸件还在外面流转却登记已销毁，账实不符，因此直接拒绝。
     *
     * 销毁是不可逆动作，一个文件只允许销毁一次（表上 uk_draft 唯一键兜底）。
     * 输入文件编号用于二次确认，避免误操作点错行 —— 编号必须与当前行完全一致。
     *
     * POST /dms/doc_recycle/destroy { draft_id, doc_code, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function destroy(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId   = (int) $request->param('draft_id', 0, 'intval');
        $inputCode = trim((string) $request->param('doc_code', ''));
        $remark    = trim((string) $request->param('remark', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }
        if ($inputCode === '') {
            return json(['code' => 400, 'msg' => '请输入文件编号以确认销毁']);
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_version')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        // 二次确认：编号必须与列表行上的编号一致（忽略首尾空格与大小写）
        if (strcasecmp($inputCode, trim((string) $draft['doc_code'])) !== 0) {
            return json(['code' => 400, 'msg' => '文件编号与当前文件不一致，请核对后重新输入']);
        }

        // 已销毁不允许重复登记
        if ($this->getDestroyLog($draftId)) {
            return json(['code' => 400, 'msg' => '该文件已完成纸质销毁登记，请勿重复操作']);
        }

        // 销毁对象是纸质副本：必须实际打印过才存在纸件；
        // 「需要发放但从未打印」的文件没有纸件产生，不参与销毁。
        $printInfo = $this->buildPrintInfo($draftId);
        if (!$printInfo['printed']) {
            return json(['code' => 400, 'msg' => '该文件尚无打印记录，不存在可供销毁的纸质副本']);
        }

        // 若该文件有签收记录，则要求纸质副本已全部回收：
        // 签收过的纸件还在接收人手上时销毁，会造成账实不符。
        $info = $this->buildRecycleInfo($draftId);
        if ($info['has_sign'] && !$info['all_done']) {
            return json([
                'code' => 400,
                'msg'  => '该文件尚有 ' . $info['pending_count'] . ' 份纸质副本未回收，请先完成回收再销毁',
            ]);
        }

        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();
        $now      = date('Y-m-d H:i:s');

        try {
            Db::name(self::DESTROY_LOG_TABLE)->insert([
                'draft_id'          => $draftId,
                'doc_code'          => (string) $draft['doc_code'],
                'doc_name'          => (string) $draft['doc_name'],
                'doc_version'       => (string) $draft['doc_version'],
                'destroy_user_id'   => $userId,
                'destroy_user_name' => (string) $userName,
                'destroy_time'      => $now,
                'remark'            => $remark,
                'create_time'       => $now,
            ]);
        } catch (\Exception $e) {
            // 唯一键冲突：并发下另一请求已先写入
            if ($this->getDestroyLog($draftId)) {
                return json(['code' => 400, 'msg' => '该文件已完成纸质销毁登记，请勿重复操作']);
            }
            return json(['code' => 500, 'msg' => '销毁登记失败：' . $e->getMessage()]);
        }

        $log = $this->getDestroyLog($draftId);

        return json([
            'code' => 200,
            'msg'  => '销毁登记成功',
            'data' => [
                'is_destroyed'      => 1,
                'can_destroy'       => 0,
                'destroy_time'      => $log ? (string) $log['destroy_time'] : $now,
                'destroy_user_name' => $log ? (string) $log['destroy_user_name'] : (string) $userName,
            ],
        ]);
    }

    /**
     * 归档档案盒候选列表（供「归档」弹窗的搜索下拉使用）
     *
     * GET /dms/doc_recycle/archive_boxes?draft_id=&keyword=
     *
     * 需求 2.1 的匹配口径：
     *   · 档案盒绑定的文档分类 与 文件的文档分类 一致 → 可归档（matched = 1）；
     *   · 档案盒未绑定任何分类 → 视为「不限制放置的文档分类」，同样可归档；
     *   · 档案盒绑定了分类但都不包含本文件的分类 → 不可归档（matched = 0，前端置灰并给出原因）。
     *
     * 为什么由后端判定匹配而不是前端过滤：分类绑定是多对多，
     * 前端要拿全量分类关系再算交集，容易与档案盒模块的口径走样；
     * 这里与「档案盒管理」读写同一张关联表，判定结果只有一处来源。
     *
     * 已放满的档案盒仍返回（matched = 1），前端提示「已满」，
     * 让用户明白不是分类不匹配，而是盒子装不下了。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function archiveBoxes(Request $request)
    {
        $draftId = (int) $request->param('draft_id', 0, 'intval');
        $keyword = trim((string) $request->param('keyword', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_version, category_id, category_name')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        $draftCategoryId = (int) $draft['category_id'];

        // ---------- 档案盒 + 已绑定的分类 ----------
        $query = Db::name(self::ARCHIVE_BOX_TABLE);
        if ($keyword !== '') {
            $query->where('box_no|box_name', 'like', '%' . $keyword . '%');
        }
        $boxes = $query->order('id asc')->field('id, box_no, box_name, remark')->select();

        $boxIds = [];
        foreach ($boxes ?: [] as $b) {
            $boxIds[] = (int) $b['id'];
        }

        // box_id => [category_id, ...]
        $relMap = [];
        if (!empty($boxIds)) {
            $rels = Db::name(self::ARCHIVE_BOX_CATEGORY_TABLE)
                ->whereIn('box_id', $boxIds)
                ->field('box_id, category_id')
                ->select();
            foreach ($rels ?: [] as $r) {
                $relMap[(int) $r['box_id']][] = (int) $r['category_id'];
            }
        }

        // 分类名（用于回显「该盒限定哪些分类」，让不匹配的原因一目了然）
        $catIds = [];
        foreach ($relMap as $ids) {
            foreach ($ids as $cid) {
                $catIds[$cid] = true;
            }
        }
        $catNameMap = [];
        if (!empty($catIds)) {
            try {
                $cats = Db::name('dms_doc_category')
                    ->whereIn('id', array_keys($catIds))
                    ->whereNull('delete_time')
                    ->field('id, category_name')
                    ->select();
                foreach ($cats ?: [] as $c) {
                    $catNameMap[(int) $c['id']] = (string) $c['category_name'];
                }
            } catch (\Exception $e) {
                $catNameMap = [];
            }
        }

        // 每个档案盒当前已归档的文件数 / 份数 + 装在哪个柜
        $boxStat = $this->boxArchiveStat($boxIds);

        $list = [];
        foreach ($boxes ?: [] as $b) {
            $boxId = (int) $b['id'];
            $boundCats = isset($relMap[$boxId]) ? $relMap[$boxId] : [];

            // ---------- 需求 2.1 分类匹配判定 ----------
            $matched = true;
            $matchReason = '';
            if (empty($boundCats)) {
                // 未绑定分类 = 不限制放置的文档分类
                $matchReason = '未绑定分类，不限制文档分类';
            } elseif ($draftCategoryId > 0 && in_array($draftCategoryId, $boundCats, true)) {
                $matchReason = '分类匹配';
            } else {
                $matched = false;
                $names = [];
                foreach ($boundCats as $cid) {
                    if (isset($catNameMap[$cid]) && $catNameMap[$cid] !== '') {
                        $names[] = $catNameMap[$cid];
                    }
                }
                $matchReason = $draftCategoryId > 0
                    ? '该档案盒限定：' . (empty($names) ? '其他分类' : implode('、', $names))
                    : '该文件未设置文档分类，无法放入限定了分类的档案盒';
            }

            $stat = isset($boxStat[$boxId]) ? $boxStat[$boxId] : ['doc_count' => 0, 'copy_count' => 0, 'place' => null];

            $boundNames = [];
            foreach ($boundCats as $cid) {
                if (isset($catNameMap[$cid]) && $catNameMap[$cid] !== '') {
                    $boundNames[] = $catNameMap[$cid];
                }
            }

            $list[] = [
                'id'            => $boxId,
                'box_no'        => (string) $b['box_no'],
                'box_name'      => (string) $b['box_name'],
                'remark'        => (string) $b['remark'],
                'category_ids'  => $boundCats,
                'category_text' => empty($boundNames) ? '' : implode('、', $boundNames),
                // 匹配结果：1 可归档，0 不可归档（分类不匹配）
                'matched'       => $matched ? 1 : 0,
                'match_reason'  => $matchReason,
                // 是否已放入档案柜（未放入柜子的盒子也允许归档，只是暂时没有物理位置）
                'placed'        => $stat['place'] ? 1 : 0,
                'place'         => $stat['place'],
                'doc_count'     => $stat['doc_count'],
                'copy_count'    => $stat['copy_count'],
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'draft' => [
                    'draft_id'      => (int) $draft['id'],
                    'doc_code'      => (string) $draft['doc_code'],
                    'doc_name'      => (string) $draft['doc_name'],
                    'doc_version'   => (string) $draft['doc_version'],
                    'category_id'   => $draftCategoryId,
                    'category_name' => (string) $draft['category_name'],
                ],
                'boxes' => $list,
            ],
        ]);
    }

    /**
     * 执行纸质档案归档：把该文件「全部已回收的纸质副本」一并归档到指定档案盒
     *
     * POST /dms/doc_recycle/archive { draft_id, box_id, remark }
     *
     * 需求 2.2 口径：
     *   · 归档对象 = 该文件所有【已回收】的纸质副本，而不是只归档 1 份；
     *     文件有 3 份回收件，就写 3 条归档记录，同一个归档批次号；
     *   · 未回收的纸件不允许归档（实物还在流转，不能登记为已入库）；
     *   · 档案盒分类必须匹配（未绑定分类视为不限制）；
     *   · 已归档过的副本不重复归档，整体在一个事务里完成，避免半批入库。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function archive(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId = (int) $request->param('draft_id', 0, 'intval');
        $boxId   = (int) $request->param('box_id', 0, 'intval');
        $remark  = trim((string) $request->param('remark', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }
        if ($boxId <= 0) {
            return json(['code' => 400, 'msg' => '请选择要归档到的档案盒']);
        }

        // ---------- 文件 ----------
        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_version, category_id')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        // ---------- 档案盒 ----------
        $box = Db::name(self::ARCHIVE_BOX_TABLE)->where('id', $boxId)->find();
        if (!$box) {
            return json(['code' => 404, 'msg' => '档案盒不存在']);
        }

        // ---------- 需求 2.1：分类匹配校验（后端必须再判一次，不能只靠前端置灰） ----------
        $boundCats = $this->boxCategoryIds($boxId);
        $draftCategoryId = (int) $draft['category_id'];
        if (!empty($boundCats)) {
            if ($draftCategoryId <= 0 || !in_array($draftCategoryId, $boundCats, true)) {
                return json([
                    'code' => 400,
                    'msg'  => '所选档案盒与文件分类不匹配，请选择分类相符的档案盒',
                ]);
            }
        }

        // ---------- 归档对象：该文件全部已回收的纸质副本 ----------
        $info = $this->buildRecycleInfo($draftId);
        $recycledBarcodes = $info['recycled_barcodes'];

        if (empty($recycledBarcodes)) {
            return json([
                'code' => 400,
                'msg'  => $info['has_sign']
                    ? '该文件尚未回收任何纸质副本，请先完成回收再归档'
                    : '该文件无签收与回收记录，暂无可归档的纸质档案',
            ]);
        }

        // 已归档过的份次剔除，避免重复入库
        $archivedBarcodes = $this->archivedBarcodes($draftId);
        $archivedMap = array_flip($archivedBarcodes);

        $toArchive = [];
        foreach ($recycledBarcodes as $barcode) {
            if (isset($archivedMap[$barcode])) {
                continue;
            }
            $parsed = $this->parseInput($barcode, 0);
            $toArchive[] = [
                'barcode' => $barcode,
                'page_no' => $parsed[0],
                'copy_no' => $parsed[1],
            ];
        }

        if (empty($toArchive)) {
            return json([
                'code' => 400,
                'msg'  => '该文件的纸质副本已全部归档，无需重复操作',
            ]);
        }

        // ---------- 写归档记录（整批一个事务） ----------
        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());
        $batchNo  = 'AR' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        Db::startTrans();
        try {
            $rows = [];
            foreach ($toArchive as $item) {
                $rows[] = [
                    'archive_batch_no'  => $batchNo,
                    'draft_id'          => $draftId,
                    'doc_code'          => (string) $draft['doc_code'],
                    'doc_name'          => (string) $draft['doc_name'],
                    'doc_version'       => (string) $draft['doc_version'],
                    'box_id'            => $boxId,
                    'box_no'            => (string) $box['box_no'],
                    'box_name'          => (string) $box['box_name'],
                    'barcode'           => (string) $item['barcode'],
                    'page_no'           => (int) $item['page_no'],
                    'copy_no'           => (int) $item['copy_no'],
                    'archive_user_id'   => $userId,
                    'archive_user_name' => $userName,
                    'archive_time'      => $now,
                    'remark'            => $remark,
                    'create_time'       => $now,
                ];
            }
            Db::name(self::ARCHIVE_LOG_TABLE)->insertAll($rows);
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            // uk_barcode 冲突：并发下另一请求已把同一份次归档
            return json(['code' => 400, 'msg' => '该文件的纸质副本正在被归档，请刷新后重试']);
        }

        return json([
            'code' => 200,
            'msg'  => '归档成功，共归档 ' . count($toArchive) . ' 份纸质档案到「' . $box['box_no'] . '」',
            'data' => [
                'batch_no'       => $batchNo,
                'draft_id'       => $draftId,
                'box_id'         => $boxId,
                'box_no'         => (string) $box['box_no'],
                'box_name'       => (string) $box['box_name'],
                'archived_copies'=> count($toArchive),
                // 该文件归档后的整体状态，前端据此刷新列表按钮
                'total_copies'   => count($recycledBarcodes),
                'archived_before'=> count($archivedBarcodes),
                'all_archived'   => (count($archivedBarcodes) + count($toArchive)) >= count($recycledBarcodes),
                'archive_time'   => $now,
                'archive_user_name' => $userName,
            ],
        ]);
    }

    /**
     * 某文件最近一次归档所在的档案盒（供列表展示「已归档到哪个盒」）
     *
     * @param int $draftId
     * @return array ['box_no' => string, 'box_name' => string, 'archive_time' => string]
     */
    private function firstArchiveBox($draftId)
    {
        $empty = ['box_no' => '', 'box_name' => '', 'archive_time' => ''];
        try {
            $row = Db::name(self::ARCHIVE_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->field('box_no, box_name, archive_time')
                ->find();
        } catch (\Exception $e) {
            return $empty;
        }
        if (!$row) {
            return $empty;
        }
        return [
            'box_no'       => (string) $row['box_no'],
            'box_name'     => (string) $row['box_name'],
            'archive_time' => (string) $row['archive_time'],
        ];
    }

    /**
     * 档案盒已绑定的文档分类ID列表
     *
     * @param int $boxId
     * @return array
     */
    private function boxCategoryIds($boxId)
    {
        try {
            $rows = Db::name(self::ARCHIVE_BOX_CATEGORY_TABLE)
                ->where('box_id', (int) $boxId)
                ->column('category_id');
        } catch (\Exception $e) {
            return [];
        }
        $ids = [];
        foreach ($rows ?: [] as $v) {
            $n = (int) $v;
            if ($n > 0) {
                $ids[] = $n;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * 某文件已归档的纸质副本条码
     *
     * 表不存在时返回空数组，保证「文件回收」页在未执行建表脚本时仍可正常打开。
     *
     * @param int $draftId
     * @return array
     */
    private function archivedBarcodes($draftId)
    {
        try {
            $rows = Db::name(self::ARCHIVE_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->column('barcode');
        } catch (\Exception $e) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map('trim', $rows ?: []))));
    }

    /**
     * 批量统计档案盒的归档情况（已归档文件数 / 份数 / 所在柜位）
     *
     * @param array $boxIds
     * @return array box_id => ['doc_count' => int, 'copy_count' => int, 'place' => array|null]
     */
    private function boxArchiveStat(array $boxIds)
    {
        if (empty($boxIds)) {
            return [];
        }

        $stat = [];
        foreach ($boxIds as $bid) {
            $stat[(int) $bid] = ['doc_count' => 0, 'copy_count' => 0, 'place' => null];
        }

        // 份数：归档记录条数
        try {
            $rows = Db::name(self::ARCHIVE_LOG_TABLE)
                ->whereIn('box_id', $boxIds)
                ->field('box_id, draft_id')
                ->select();
            $docMap = [];
            foreach ($rows ?: [] as $r) {
                $bid = (int) $r['box_id'];
                if (!isset($stat[$bid])) {
                    continue;
                }
                $stat[$bid]['copy_count']++;
                $docMap[$bid][(int) $r['draft_id']] = true;
            }
            foreach ($docMap as $bid => $docs) {
                $stat[(int) $bid]['doc_count'] = count($docs);
            }
        } catch (\Exception $e) {
            // 表未建：全部按 0 展示
        }

        // 所在柜位
        try {
            $slots = Db::name('dms_archive_cabinet_slot')
                ->whereIn('box_id', $boxIds)
                ->field('box_id, cabinet_id, layer_no, slot_no')
                ->select();
            $cabinetNos = [];
            foreach ($slots ?: [] as $s) {
                $cid = (int) $s['cabinet_id'];
                if (!isset($cabinetNos[$cid])) {
                    $cabinetNos[$cid] = (string) Db::name('dms_archive_cabinet')->where('id', $cid)->value('cabinet_no');
                }
                $bid = (int) $s['box_id'];
                if (isset($stat[$bid])) {
                    $stat[$bid]['place'] = [
                        'cabinet_id' => $cid,
                        'cabinet_no' => $cabinetNos[$cid],
                        'layer_no'   => (int) $s['layer_no'],
                        'slot_no'    => (int) $s['slot_no'],
                    ];
                }
            }
        } catch (\Exception $e) {
            // 档案柜表缺失时不给位置信息
        }

        return $stat;
    }

    /**
     * 当前登录用户（供销毁弹窗展示「将以谁的身份登记销毁」）
     *
     * GET /dms/doc_recycle/current_user
     * @return \think\response\Json
     */
    public function currentUserInfo()
    {
        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'user_id'   => (int) $this->getUserId(),
                'username'  => $this->getUsername(),
                'real_name' => $this->getRealname(),
            ],
        ]);
    }

    /**
     * 取文件的销毁登记（无登记返回 null）
     *
     * 表不存在等异常一律吞掉返回 null，保证「文件回收」列表在未执行建表脚本时仍能打开。
     *
     * @param int $draftId
     * @return array|null
     */
    private function getDestroyLog($draftId)
    {
        try {
            $row = Db::name(self::DESTROY_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->find();
        } catch (\Exception $e) {
            return null;
        }
        return $row ?: null;
    }

    /**
     * 文件的纸质打印情况（销毁的判断依据）
     *
     * 销毁的对象是「实际打印出来的纸质副本」，而不是「已签收的副本」：
     *   · 已打印 → 物理上存在纸件，需要销毁；
     *   · 需要发放但从未打印 → 根本没有纸件产生，无需销毁。
     * 因此不能沿用 buildRecycleInfo() 的「必须有签收记录」口径——那样会让
     * 打印了却无人签收的文件永远无法销毁（纸件实际已存在）。
     *
     * @param int $draftId
     * @return array ['printed' => bool, 'print_count' => int, 'last_print_time' => string]
     */
    private function buildPrintInfo($draftId)
    {
        $draftId = (int) $draftId;

        try {
            $rows = Db::name(self::PRINT_LOG_TABLE)
                ->where('draft_id', $draftId)
                ->field('barcode, print_time')
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return ['printed' => false, 'print_count' => 0, 'last_print_time' => ''];
        }

        // 与 issued_count 同口径：过滤掉不含页码的旧版台账条码，
        // 它们无法定位到具体某页，也就无法对应到一份确定的纸质副本。
        $barcodes = [];
        $lastTime = '';
        foreach ($rows ?: [] as $r) {
            $bc = trim((string) $r['barcode']);
            if ($bc === '') {
                continue;
            }
            $parsed = $this->parseInput($bc, 0);
            if ($parsed[0] <= 0) {
                continue;
            }
            $barcodes[$bc] = true;
            if (!empty($r['print_time']) && $r['print_time'] > $lastTime) {
                $lastTime = (string) $r['print_time'];
            }
        }

        $count = count($barcodes);

        return [
            'printed'         => $count > 0,
            'print_count'     => $count,
            'last_print_time' => $lastTime,
        ];
    }

    /**
     * 按条码回收一份（供「文件废止」等其它入口复用同一套口径）
     *
     * 为什么单独抽出来：废止流程审批通过后也需要回收纸质副本，
     * 回收记录必须与「文件回收」模块共用 els_dms_doc_recycle_log，
     * 因此条码解析、归属校验、防重复回收的判断一律走这里的实现，
     * 避免两处各写一套导致「A 处能回收、B 处提示已回收」这种不一致。
     *
     * @param int    $draftId
     * @param string $barcode
     * @param int    $userId
     * @param string $userName
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public function recycleByBarcode($draftId, $barcode, $userId, $userName)
    {
        $draftId = (int) $draftId;
        $barcode = trim((string) $barcode);

        if ($draftId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少文件ID'];
        }
        if ($barcode === '') {
            return ['code' => 400, 'msg' => '请扫码或输入条码 / 页码'];
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name')
            ->find();
        if (!$draft) {
            return ['code' => 404, 'msg' => '文件不存在或已删除'];
        }

        $info = $this->buildRecycleInfo($draftId);
        if (!$info['has_sign']) {
            return ['code' => 400, 'msg' => '该文件无签收记录，无法回收'];
        }

        list($pageNo, $copyNo, $reprintSeq, $err) = $this->parseInput($barcode, $draftId);
        if ($err !== '') {
            return ['code' => 400, 'msg' => $err];
        }

        return $this->recycleOne($draftId, $draft['doc_code'], $pageNo, $copyNo, $reprintSeq, (int) $userId, (string) $userName);
    }

    // ========================================================================
    // 签收（扫码 / 输入条码）
    // ========================================================================

    /**
     * 文件签收 - 扫码/输入条码查询
     *
     * 与记录签收（DocRecycle 之外的 RecordManage::recordSignScan）同一套逻辑：
     * 扫页脚条码定位到「哪一份文件的哪一页哪一份次」，校验签收人是否属于发放部门。
     *
     * 文件与记录的关键差异：文件的发放对象是「部门」而非具体的人
     * （paper_dept_list: [{dept_id, copies}]），因此校验口径是
     * 「当前用户所属部门在发放部门列表内」，而不是「当前用户 == 发放对象」。
     *
     * GET /dms/doc_recycle/sign_scan?draft_id=&barcode=
     * @param Request $request
     * @return \think\response\Json
     */
    public function signScan(Request $request)
    {
        $draftId = (int) $request->param('draft_id', 0, 'intval');
        $barcode = trim((string) $request->param('barcode', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码内容']);
        }

        $draft = $this->findDoc($draftId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        // 条码必须指向当前文件，避免在 A 文件的签收窗口扫到 B 文件的条码
        list($pageNo, $copyNo, $reprintSeq, $err) = $this->parseInput($barcode, $draftId);
        if ($err !== '') {
            return json(['code' => 400, 'msg' => $err]);
        }

        $user = $this->currentUser();
        if (!$user) {
            return json(['code' => 401, 'msg' => '当前登录用户不存在']);
        }

        // 发放部门校验
        $deptIds = $this->issueDeptIds($draft);
        $userDept = (int) $user['department_id'];
        $isMatch = in_array($userDept, $deptIds, true);

        // 目标条码规范化：带份次/补打序号的按原样；
        // 纯页码则取该页第一个「已发放且未签收」的份次，实现逐份签收
        $targetBarcode = $this->normalizeBarcode($draftId, $pageNo, $copyNo, $reprintSeq);
        if ($copyNo <= 0 && $reprintSeq <= 0) {
            $picked = $this->pickPendingCopy($draftId, $pageNo, self::SIGN_LOG_TABLE);
            if ($picked !== '') {
                $targetBarcode = $picked;
                $pp = $this->parseInput($picked, 0);
                $copyNo     = $pp[1];
                $reprintSeq = $pp[2];
            }
        }

        $signed = Db::name(self::SIGN_LOG_TABLE)
            ->where('draft_id', $draftId)
            ->where('barcode', $targetBarcode)
            ->find();

        // 该条码是否在发放台账里存在（没打印过的份次不允许签收）
        $issued = $this->isIssued($draftId, $targetBarcode, $pageNo, $copyNo, $reprintSeq);

        return json([
            'code' => 200,
            'msg'  => 'ok',
            'data' => [
                'barcode'        => $targetBarcode,
                'input'          => $barcode,
                'page_no'        => $pageNo,
                'copy_no'        => $copyNo,
                'reprint_seq'    => $reprintSeq,
                'is_match'       => $isMatch,
                'already_signed' => $signed ? true : false,
                'is_issued'      => $issued,
                'record'         => [
                    'record_no'         => $draft['doc_code'] ?: '',
                    'product_name'      => $draft['doc_name'] ?: '',
                    'template_name'     => $draft['doc_name'] ?: '',
                    'template_version'  => $draft['doc_version'] ?: '',
                    'template_code'     => $draft['doc_code'] ?: '',
                    'issue_target_name' => $this->deptNames($deptIds),
                    'status'            => 'effective',
                ],
                'current_user' => [
                    'username'  => $user['username'],
                    'real_name' => $user['real_name'] ?: '',
                    'dept_name' => $this->deptName($userDept),
                ],
            ],
        ]);
    }

    /**
     * 文件签收 - 提交签收（密码重新认证 + 写签名与签收记录）
     *
     * POST /dms/doc_recycle/sign_submit { draft_id, barcode, password }
     * @param Request $request
     * @return \think\response\Json
     */
    public function signSubmit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId  = (int) $request->param('draft_id', 0, 'intval');
        $barcode  = trim((string) $request->param('barcode', ''));
        $password = (string) $request->param('password', '');

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }
        if ($barcode === '') {
            return json(['code' => 400, 'msg' => '请扫码或输入条码内容']);
        }
        if ($password === '') {
            return json(['code' => 400, 'msg' => '请输入签名密码']);
        }

        $draft = $this->findDoc($draftId);
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文件不存在或已删除']);
        }

        list($pageNo, $copyNo, $reprintSeq, $err) = $this->parseInput($barcode, $draftId);
        if ($err !== '') {
            return json(['code' => 400, 'msg' => $err]);
        }

        // 1. 身份与密码验证（21 CFR Part 11 §11.200 重新认证）
        $user = $this->currentUser();
        if (!$user) {
            return json(['code' => 401, 'msg' => '当前登录用户不存在']);
        }
        if ((int) $user['status'] !== 1) {
            return json(['code' => 401, 'msg' => '当前登录用户已停用，无法签收']);
        }
        if (!\app\dms\service\DmsSignService::checkPassword($password, $user['password'])) {
            return json(['code' => 401, 'msg' => '签名密码错误，请重新输入']);
        }

        // 2. 发放部门校验：文件发给部门，部门内任一成员均可签收
        $deptIds  = $this->issueDeptIds($draft);
        $userDept = (int) $user['department_id'];
        if (!in_array($userDept, $deptIds, true)) {
            return json(['code' => 403, 'msg' => '文件接收人不正确，仅发放部门成员可签收']);
        }

        // 3. 必须是已打印发放的份次才能签收
        //    纯页码时先推进到该页下一个「已发放且未签收」的份次，实现逐份签收
        $targetBarcode = $this->normalizeBarcode($draftId, $pageNo, $copyNo, $reprintSeq);
        if ($copyNo <= 0 && $reprintSeq <= 0) {
            $picked = $this->pickPendingCopy($draftId, $pageNo, self::SIGN_LOG_TABLE);
            if ($picked === '') {
                // 该页要么从未发放，要么已全部签收，两种情况提示不同
                $issueBarcodes = $this->filterValidBarcodes(
                    $this->safeColumn(self::PRINT_LOG_TABLE, 'draft_id', $draftId, 'barcode')
                );
                $issuedThisPage = false;
                foreach ($issueBarcodes as $b) {
                    $p = $this->parseInput($b, 0);
                    if ($p[0] === $pageNo) { $issuedThisPage = true; break; }
                }
                return json(['code' => 400, 'msg' => $issuedThisPage
                    ? '第 ' . $pageNo . ' 页的份次已全部签收'
                    : '第 ' . $pageNo . ' 页尚未发放，无法签收']);
            }
            $targetBarcode = $picked;
            $pp = $this->parseInput($picked, 0);
            $copyNo     = $pp[1];
            $reprintSeq = $pp[2];
        }

        if (!$this->isIssued($draftId, $targetBarcode, $pageNo, $copyNo, $reprintSeq)) {
            return json(['code' => 400, 'msg' => '该条码尚未发放，无法签收']);
        }

        // 4. 防重复签收
        $exist = Db::name(self::SIGN_LOG_TABLE)
            ->where('draft_id', $draftId)
            ->where('barcode', $targetBarcode)
            ->find();
        if ($exist) {
            return json(['code' => 400, 'msg' => '该条码对应的份次已完成签收，请勿重复签收']);
        }

        $signTime   = date('Y-m-d H:i:s');
        $signerName = $user['real_name'] ?: $user['username'];

        // 5. 写电子签名记录（复用 els_xdms_signature，保证全系统验签口径一致）
        $manifest = [
            'signature_version' => '1.0',
            'biz_type'          => self::SIGN_BIZ_RECEIVE,
            'biz_id'            => $draftId,
            'record_no'         => $draft['doc_code'],
            'barcode'           => $targetBarcode,
            'page_no'           => $pageNo,
            'copy_no'           => $copyNo,
            'reprint_seq'       => $reprintSeq,
            'signer_id'         => (int) $user['id'],
            'signer_account'    => $user['username'],
            'signer_name'       => $signerName,
            'dept_id'           => $userDept,
            'meaning'           => '文件签收',
            'auth_method'       => 'password',
            'algorithm'         => 'HMAC-SHA256',
            'sign_time'         => $signTime,
        ];
        $manifestJson   = json_encode($manifest, JSON_UNESCAPED_UNICODE);
        $signatureValue = hash_hmac('sha256', $manifestJson, self::SIGN_SALT . '|user:' . $user['id']);
        $signatureNo    = 'SIG' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        $signatureId = (int) Db::name('xdms_signature')->insertGetId([
            'signature_no'    => $signatureNo,
            'biz_type'        => self::SIGN_BIZ_RECEIVE,
            'biz_id'          => $draftId,
            'document_id'     => $draftId,
            'version_id'      => null,
            'version_no'      => $draft['doc_version'] ?: null,
            'signer_id'       => (int) $user['id'],
            'signer_name'     => $signerName,
            'signer_title'    => null,
            'meaning'         => '文件签收',
            'auth_method'     => 'password',
            'cert_no'         => null,
            'content_hash'    => hash('sha256', $draft['doc_code'] . '|' . $targetBarcode),
            'signature_value' => $signatureValue,
            'algorithm'       => 'HMAC-SHA256',
            'timestamp_token' => null,
            'manifest'        => $manifestJson,
            'ip'              => $this->clientIp(),
            'device'          => 'web-pc',
            'status'          => 1,
            'verify_result'   => 1,
            'verify_time'     => $signTime,
            'sign_time'       => $signTime,
            'create_time'     => $signTime,
        ]);

        // 6. 写签收记录
        try {
            $signLogId = (int) Db::name(self::SIGN_LOG_TABLE)->insertGetId([
                'draft_id'     => $draftId,
                'doc_code'     => (string) $draft['doc_code'],
                'barcode'      => $targetBarcode,
                'page_no'      => $pageNo,
                'copy_no'      => $copyNo,
                'dept_id'      => $userDept,
                'signer_id'    => (int) $user['id'],
                'signer_name'  => $signerName,
                'signature_id' => $signatureId,
                'sign_time'    => $signTime,
                'create_time'  => $signTime,
            ]);
        } catch (\Exception $e) {
            // 唯一键兜底：并发下后到的那个被拦下
            return ['code' => 400, 'msg' => '该条码对应的份次已完成签收，请勿重复签收'];
        }

        return [
            'code' => 200,
            'msg'  => '文件签收成功',
            'data' => [
                'sign_log_id'  => $signLogId,
                'signature_no' => $signatureNo,
                'signer_name'  => $signerName,
                'sign_time'    => $signTime,
                'barcode'      => $targetBarcode,
            ],
        ];
    }

    // ========================================================================
    // 内部实现
    // ========================================================================

    /**
     * 取文件（排除软删除）
     *
     * @param int $draftId
     * @return array|null
     */
    private function findDoc($draftId)
    {
        $row = Db::name('dms_doc_draft')
            ->where('id', (int) $draftId)
            ->whereNull('delete_time')
            ->field('id, doc_code, doc_name, doc_version, paper_dept_list, status')
            ->find();
        return $row ?: null;
    }

    /**
     * 当前登录用户（含密码，用于重新认证校验）
     *
     * @return array|null
     */
    private function currentUser()
    {
        $username = $this->getUsername();
        if ($username === '') {
            return null;
        }
        $row = Db::name('tms_user')
            ->where('username', $username)
            ->where('is_deleted', 0)
            ->find();
        return $row ?: null;
    }

    /**
     * 文件配置的发放部门ID列表
     *
     * @param array $draft
     * @return array
     */
    private function issueDeptIds(array $draft)
    {
        $ids = [];
        $list = json_decode((string) $draft['paper_dept_list'], true);
        if (is_array($list)) {
            foreach ($list as $item) {
                if (!empty($item['dept_id'])) {
                    $ids[] = (int) $item['dept_id'];
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * 部门ID → 部门名
     *
     * @param int $deptId
     * @return string
     */
    private function deptName($deptId)
    {
        $deptId = (int) $deptId;
        if ($deptId <= 0) {
            return '';
        }
        try {
            $name = Db::name('department')->where('id', $deptId)->value('department_name');
        } catch (\Exception $e) {
            return '';
        }
        return $name ? (string) $name : '';
    }

    /**
     * 部门ID列表 → 部门名串（用于展示发放对象）
     *
     * @param array $deptIds
     * @return string
     */
    private function deptNames(array $deptIds)
    {
        $names = [];
        foreach ($deptIds as $id) {
            $n = $this->deptName($id);
            if ($n !== '') {
                $names[] = $n;
            }
        }
        return implode('、', $names);
    }

    /**
     * 取某页第一个「已发放且尚未写入指定日志表」的份次条码
     *
     * 纯页码输入场景使用：让用户不扫带份次的条码也能逐份处理，
     * 每调用一次就推进到下一份，直到该页全部处理完。
     *
     * @param int    $draftId
     * @param int    $pageNo
     * @param string $doneTable 已处理表（签收表或回收表）
     * @return string 目标条码；无可用份次时返回空串
     */
    private function pickPendingCopy($draftId, $pageNo, $doneTable)
    {
        $issued = $this->safeColumn(self::PRINT_LOG_TABLE, 'draft_id', $draftId, 'barcode');
        $issued = $this->filterValidBarcodes($issued);
        $done   = $this->safeColumn($doneTable, 'draft_id', $draftId, 'barcode');
        $pending = array_values(array_diff($issued, $done));

        foreach ($pending as $b) {
            $p = $this->parseInput($b, 0);
            if ($p[0] === (int) $pageNo) {
                return $b;
            }
        }
        return '';
    }

    /**
     * 该条码是否在发放台账内（只允许签收真实打印发放出去的份次）
     *
     * 判定要精确到「份次」：
     *   · 条码带份次/补打序号 → 必须与发放台账中的某条完全一致
     *   · 纯页码（copyNo=0）   → 该页还有未签收的发放份次即可，
     *                            由调用方随后按份次逐个签收
     * 不能简单地「该页只要有发放就算通过」，否则 ELS-4-P001-C9 这种
     * 从未打印过的份次也会被放行。
     *
     * @param int    $draftId
     * @param string $barcode
     * @param int    $pageNo
     * @param int    $copyNo
     * @param int    $reprintSeq
     * @return bool
     */
    private function isIssued($draftId, $barcode, $pageNo, $copyNo = 0, $reprintSeq = 0)
    {
        $issued = $this->safeColumn(self::PRINT_LOG_TABLE, 'draft_id', $draftId, 'barcode');
        $issued = $this->filterValidBarcodes($issued);

        // 精确到份次的条码：必须原样存在于发放台账
        if ((int) $copyNo > 0 || (int) $reprintSeq > 0) {
            return in_array($barcode, $issued, true);
        }

        // 纯页码：该页存在任一未签收的发放份次即可（后续按份次逐个签收）
        foreach ($issued as $b) {
            $p = $this->parseInput($b, 0);
            if ($p[0] === (int) $pageNo) {
                return true;
            }
        }
        return false;
    }

    /**
     * 判断某条码是否已签收
     *
     * @param int    $draftId
     * @param string $barcode
     * @return bool
     */
    private function isSigned($draftId, $barcode)
    {
        try {
            $row = Db::name(self::SIGN_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->where('barcode', $barcode)
                ->find();
        } catch (\Exception $e) {
            return false;
        }
        return $row ? true : false;
    }

    /**
     * 客户端 IP
     *
     * @return string
     */
    private function clientIp()
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($parts[0]);
        }
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }

    /**
     * 回收概览：以「已签收的条码」为回收对象集合
     *
     * 闭环口径：打印发放 → 扫码签收 → 扫码回收。
     * 回收对象是签收过的份次，而不是单纯打印过的份次 —— 没交到接收人手上就不存在回收。
     *
     * @param int $draftId
     * @return array
     */
    private function buildRecycleInfo($draftId)
    {
        $draftId = (int) $draftId;

        // 已签收条码 = 需回收的「件」（每份一次签收，补打件单独一件）
        $signedBarcodes = $this->safeColumn(self::SIGN_LOG_TABLE, 'draft_id', $draftId, 'barcode');
        $hasSign = !empty($signedBarcodes);

        // 已回收条码
        $recycledBarcodes = $this->safeColumn(self::RECYCLE_LOG_TABLE, 'draft_id', $draftId, 'barcode');

        // 待回收 = 已签收 - 已回收
        $pendingBarcodes = array_values(array_diff($signedBarcodes, $recycledBarcodes));

        $totalCount    = count($signedBarcodes);
        $recycledCount = count(array_intersect($signedBarcodes, $recycledBarcodes));
        $pendingCount  = $totalCount - $recycledCount;

        return [
            'has_sign'          => $hasSign,
            'total_count'       => $totalCount,        // 需回收份数（已签收）
            'recycled_count'    => $recycledCount,     // 已回收份数
            'pending_count'     => $pendingCount,      // 待回收份数
            'recycled_barcodes' => array_values(array_intersect($signedBarcodes, $recycledBarcodes)),
            'pending_barcodes'  => $pendingBarcodes,
            // 页码集合（去重升序）—— 需求要求展示「已经回收完成的页码」
            'recycled_pages'    => $this->barcodesToPages(array_values(array_intersect($signedBarcodes, $recycledBarcodes))),
            'pending_pages'     => $this->barcodesToPages($pendingBarcodes),
            'all_done'          => $totalCount > 0 && $recycledCount >= $totalCount,
        ];
    }

    /**
     * 取某表某文件下的条码集合（去重排序）
     *
     * @param string $table
     * @param string $ownerField
     * @param int    $ownerId
     * @param string $column
     * @return array
     */
    private function safeColumn($table, $ownerField, $ownerId, $column)
    {
        try {
            $rows = Db::name($table)->where($ownerField, (int) $ownerId)->column($column);
        } catch (\Exception $e) {
            return [];
        }
        $rows = array_values(array_unique(array_filter(array_map('trim', $rows))));
        sort($rows);
        return $rows;
    }

    /**
     * 过滤掉不含页码的旧版台账条码
     *
     * 历史上受控打印写入过 ELS{YYYYMMDD}{0000xxxx} 这类不含页码/份次的条码，
     * 它们无法定位到具体某一页，不能作为回收对象，否则会永远「回收不完」。
     *
     * @param array $barcodes
     * @return array
     */
    private function filterValidBarcodes(array $barcodes)
    {
        $out = [];
        foreach ($barcodes as $b) {
            if ($b === '') {
                continue;
            }
            // 只有能解析出页码的条码才计入回收对象
            $parsed = $this->parseInput($b, 0);
            if ($parsed[0] > 0) {
                $out[] = $b;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * 条码集合 → 页码集合（去重升序）
     *
     * @param array $barcodes
     * @return array
     */
    private function barcodesToPages(array $barcodes)
    {
        $pages = [];
        foreach ($barcodes as $b) {
            $parsed = $this->parseInput($b, 0);
            if ($parsed[0] > 0) {
                $pages[$parsed[0]] = $parsed[0];
            }
        }
        $pages = array_values($pages);
        sort($pages);
        return $pages;
    }

    /**
     * 解析回收输入，返回 [页码, 份次, 补打序号, 错误信息]
     *
     * 复用 BarcodeService::parseDocBarcode，保证与受控打印页脚条码的解析口径一致。
     *
     * @param string $input
     * @param int    $draftId 当前文件ID（校验归属，传 0 表示只解析）
     * @return array [int $pageNo, int $copyNo, int $reprintSeq, string $error]
     */
    private function parseInput($input, $draftId)
    {
        $input = trim((string) $input);
        if ($input === '') {
            return [0, 0, 0, '请扫码或输入条码 / 页码'];
        }

        // 其他业务的条码给出明确提示，避免串档
        if (preg_match('/^RC\d+-P\d+/i', $input)) {
            return [0, 0, 0, '该条码属于记录管理，请在记录回收中操作'];
        }
        if (preg_match('/^PB\d+-P\d+/i', $input)) {
            return [0, 0, 0, '该条码属于生产批记录，请在批记录回收中操作'];
        }

        return BarcodeService::parseDocBarcode($input, $draftId);
    }

    /**
     * 规范化条码：ELS-{docId}-P{page}-C{copy} / -R{seq}
     *
     * @param int $draftId
     * @param int $pageNo
     * @param int $copyNo
     * @param int $reprintSeq
     * @return string
     */
    private function normalizeBarcode($draftId, $pageNo, $copyNo, $reprintSeq = 0)
    {
        $b = 'ELS-' . (int) $draftId . '-P' . str_pad((string) (int) $pageNo, 3, '0', STR_PAD_LEFT);
        if ((int) $reprintSeq > 0) {
            $b .= '-R' . (int) $reprintSeq;
        } else {
            $b .= '-C' . (int) $copyNo;
        }
        return $b;
    }

    /**
     * 逐份回收
     *
     * 纯页码输入（copyNo=0）时，自动取该页「第一个待回收份次」，
     * 让用户扫页码也能一件一件回收，不必非得扫到带份次的条码。
     *
     * @param int    $draftId
     * @param string $docCode
     * @param int    $pageNo
     * @param int    $copyNo
     * @param int    $reprintSeq
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    private function recycleOne($draftId, $docCode, $pageNo, $copyNo, $reprintSeq, $userId, $userName)
    {
        $draftId    = (int) $draftId;
        $pageNo     = (int) $pageNo;
        $copyNo     = (int) $copyNo;
        $reprintSeq = (int) $reprintSeq;
        if ($draftId <= 0 || $pageNo <= 0) {
            return ['code' => 400, 'msg' => '参数错误：页码无效'];
        }

        $info = $this->buildRecycleInfo($draftId);

        // 确定要回收的具体条码
        if ($copyNo > 0 || $reprintSeq > 0) {
            $targetBarcode = $this->normalizeBarcode($draftId, $pageNo, $copyNo, $reprintSeq);
            if (!in_array($targetBarcode, $info['pending_barcodes'], true)) {
                // 区分「已回收」与「未签收」两种失败原因，提示才有意义
                if (in_array($targetBarcode, $info['recycled_barcodes'], true)) {
                    return ['code' => 400, 'msg' => '该条码对应的份次已回收，请勿重复回收'];
                }
                if ($this->isSigned($draftId, $targetBarcode)) {
                    return ['code' => 400, 'msg' => '该条码对应的份次已回收，请勿重复回收'];
                }
                return ['code' => 400, 'msg' => '该条码尚未签收，无法回收'];
            }
        } else {
            // 纯页码：取该页第一个未回收的份次
            $targetBarcode = '';
            foreach ($info['pending_barcodes'] as $pb) {
                $parsed = $this->parseInput($pb, 0);
                if ($parsed[0] === $pageNo) {
                    $targetBarcode = $pb;
                    break;
                }
            }
            if ($targetBarcode === '') {
                // 该页已全部回收 / 从未签收
                $signedThisPage = false;
                $all = $this->safeColumn(self::SIGN_LOG_TABLE, 'draft_id', $draftId, 'barcode');
                foreach ($all as $sb) {
                    $parsed = $this->parseInput($sb, 0);
                    if ($parsed[0] === $pageNo) { $signedThisPage = true; break; }
                }
                if ($signedThisPage) {
                    return ['code' => 400, 'msg' => '第 ' . $pageNo . ' 页的份次已全部回收'];
                }
                return ['code' => 400, 'msg' => '第 ' . $pageNo . ' 页尚未签收，无法回收'];
            }
            // 反解出份次信息用于回显
            $p = $this->parseInput($targetBarcode, 0);
            $copyNo     = $p[1];
            $reprintSeq = $p[2];
        }

        // 防重复回收（唯一键兜底并发）
        $exist = Db::name(self::RECYCLE_LOG_TABLE)
            ->where('draft_id', $draftId)
            ->where('barcode', $targetBarcode)
            ->find();
        if ($exist) {
            return ['code' => 400, 'msg' => '该条码对应的份次已回收，请勿重复回收'];
        }

        $now = date('Y-m-d H:i:s');
        try {
            Db::name(self::RECYCLE_LOG_TABLE)->insert([
                'draft_id'          => $draftId,
                'doc_code'          => (string) $docCode,
                'page_no'           => $pageNo,
                'barcode'           => $targetBarcode,
                'copy_no'           => $copyNo,
                'recycle_user_id'   => (int) $userId,
                'recycle_user_name' => (string) $userName,
                'recycle_time'      => $now,
                'create_time'       => $now,
            ]);
        } catch (\Exception $e) {
            return ['code' => 400, 'msg' => '该条码对应的份次已回收，请勿重复回收'];
        }

        $after = $this->buildRecycleInfo($draftId);

        return [
            'code' => 200,
            'msg'  => '第 ' . $pageNo . ' 页'
                . ($copyNo > 0 ? '（第 ' . $copyNo . ' 份）' : '')
                . ($reprintSeq > 0 ? '（补打 ' . $reprintSeq . '）' : '')
                . '回收成功',
            'data' => [
                'page_no'        => $pageNo,
                'copy_no'        => $copyNo,
                'reprint_seq'    => $reprintSeq,
                'barcode'        => $targetBarcode,
                'total_count'    => $after['total_count'],
                'recycled_count' => $after['recycled_count'],
                'pending_count'  => $after['pending_count'],
                'recycled_pages' => $after['recycled_pages'],
                'pending_pages'  => $after['pending_pages'],
                'all_done'       => $after['all_done'],
            ],
        ];
    }

    /**
     * 已回收明细（倒序，序号递减）
     *
     * @param int $draftId
     * @return array
     */
    private function recycleLogs($draftId)
    {
        try {
            $rows = Db::name(self::RECYCLE_LOG_TABLE)
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $list[] = [
                'id'                => (int) $r['id'],
                'seq'               => $seq--,
                'page_no'           => (int) $r['page_no'],
                'copy_no'           => (int) $r['copy_no'],
                'barcode'           => $r['barcode'] ?: '',
                'recycle_user_name' => $r['recycle_user_name'] ?: '',
                'recycle_time'      => $r['recycle_time'] ?: '',
            ];
        }
        return $list;
    }

    /**
     * 已发放明细（打印台账，倒序，序号递减）
     *
     * 对应记录回收里的「签收记录」分节：文件走的是打印发放，
     * 发放台账即签收依据，展示出来让用户知道该回收哪些份次。
     *
     * @param int $draftId
     * @return array
     */
    private function issueLogs($draftId)
    {
        try {
            $rows = Db::name('dms_doc_print_log')
                ->where('draft_id', (int) $draftId)
                ->order('id desc')
                ->select();
        } catch (\Exception $e) {
            return [];
        }

        $list = [];
        $seq  = count($rows);
        foreach ($rows as $r) {
            $parsed = $this->parseInput($r['barcode'], 0);
            if ($parsed[0] <= 0) {
                continue;   // 旧版无页码条码不计入发放明细
            }
            $list[] = [
                'id'           => (int) $r['id'],
                'seq'          => $seq--,
                'page_no'      => $parsed[0],
                'copy_no'      => $parsed[1],
                'barcode'      => $r['barcode'] ?: '',
                'print_user_name' => $r['print_username'] ?: '',
                'print_time'   => $r['print_time'] ?: '',
            ];
        }
        return $list;
    }
}
