<?php
namespace app\dms\controller;

use think\Request;
use think\Db;

/**
 * 档案管理 —— 纸质档案
 *
 * 业务口径：
 *   · 一份「纸质档案」= 装订成册交给档案室保管的原始纸件（一本批记录、
 *     一套工艺规程……），登记要素为：档案编号、档案名称、档案页数、所在位置；
 *   · 档案编号由用户自定义输入，全局唯一（表上 uk_archive_no 兜底并发）；
 *   · 所在位置 = 放置该档案的档案盒，展示时拼成「柜号-层-位」的物理柜位，
 *     档案盒未放入档案柜时只显示盒号，避免给人「已经上架」的错觉；
 *   · 新建档案默认为「在库」，只有销毁后才是「已销毁」，销毁需二次确认并留痕。
 *
 * 列表同时汇聚两类数据（需求 5）：
 *   1. 手工登记的纸质档案（els_dms_archive_file）—— 可编辑、可销毁；
 *   2. 文件在「文件回收」模块归档进档案盒的纸质副本（els_dms_doc_archive_log）——
 *      已在文件回收模块完成归档，这里只做台账展示与销毁登记。
 * 两者都以「档案编号」作为对外检索口径，来源（手工登记 / 文件归档）由 source 字段区分。
 *
 * Class ArchiveFile
 * @package app\dms\controller
 */
class ArchiveFile extends Base
{
    /** 手工登记的纸质档案 */
    const FILE_TABLE = 'dms_archive_file';

    /** 档案盒 */
    const BOX_TABLE = 'dms_archive_box';

    /** 档案盒 ↔ 文档分类 */
    const BOX_CATEGORY_TABLE = 'dms_archive_box_category';

    /** 档案柜 */
    const CABINET_TABLE = 'dms_archive_cabinet';

    /** 档案柜的格（记录档案盒放在哪个柜哪一层哪一位） */
    const SLOT_TABLE = 'dms_archive_cabinet_slot';

    /** 文件回收模块写入的归档记录（按份存储） */
    const ARCHIVE_LOG_TABLE = 'dms_doc_archive_log';

    /** 文件纸质副本销毁日志 */
    const DESTROY_LOG_TABLE = 'dms_doc_destroy_log';

    /** 受控文件主表 */
    const DRAFT_TABLE = 'dms_doc_draft';

    /** 状态：在库 */
    const STATUS_IN_STOCK = 'in_stock';

    /** 状态：已出借（借阅发放后，由档案借阅模块置入） */
    const STATUS_BORROWED = 'borrowed';

    /** 状态：已销毁 */
    const STATUS_DESTROYED = 'destroyed';

    /** 档案页数上限：防止误输入写出 10 位以上的脏数据 */
    const MAX_PAGE_COUNT = 1000000;

    /**
     * 档案管理页面
     */
    public function index()
    {
        return $this->fetch('archive_file/index');
    }

    // ========================================================================
    // 列表
    // ========================================================================

    /**
     * 档案列表（手工登记的纸质档案 + 文件归档数据）
     *
     * GET /dms/archive_file/getList?keyword=&status=&position=&source=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword  = trim((string) $request->param('keyword', ''));
        $status   = trim((string) $request->param('status', ''));
        $position = trim((string) $request->param('position', ''));
        $source   = trim((string) $request->param('source', ''));

        $placeMap = $this->boxPlaceMap();

        $list = [];
        if ($source !== 'doc') {
            $list = $this->manualFileRows($keyword, $status, $position, $placeMap);
        }
        if ($source !== 'manual') {
            // 手工登记的档案编号用于识别「同一份档案被归档数据重复计入」
            $manualNos = $this->manualArchiveNoMap();
            $list = array_merge($list, $this->docArchiveRows($keyword, $status, $position, $placeMap, $manualNos));
        }

        // 最新登记的排在前面，便于刚创建完就能看到
        usort($list, function ($a, $b) {
            $ta = (string) $a['create_time'];
            $tb = (string) $b['create_time'];
            if ($ta === $tb) {
                return $b['id'] <=> $a['id'];
            }
            return strcmp($tb, $ta);
        });

        $stat = [
            'total'     => count($list),
            'in_stock'  => 0,
            'borrowed'  => 0,
            'destroyed' => 0,
            'manual'    => 0,
            'doc'       => 0,
        ];
        foreach ($list as $r) {
            if ($r['status'] === self::STATUS_DESTROYED) {
                $stat['destroyed']++;
            } elseif ($r['status'] === self::STATUS_BORROWED) {
                $stat['borrowed']++;
            } else {
                $stat['in_stock']++;
            }
            if ($r['source'] === 'doc') {
                $stat['doc']++;
            } else {
                $stat['manual']++;
            }
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => $list,
            'stat' => $stat,
        ]);
    }

    /**
     * 手工登记的纸质档案
     *
     * @param string $keyword
     * @param string $status
     * @param string $position
     * @param array  $placeMap
     * @return array
     */
    private function manualFileRows($keyword, $status, $position, array $placeMap)
    {
        $query = Db::name(self::FILE_TABLE);

        if ($keyword !== '') {
            $query->where('archive_no|archive_name', 'like', '%' . $keyword . '%');
        }
        if ($status === self::STATUS_IN_STOCK || $status === self::STATUS_BORROWED || $status === self::STATUS_DESTROYED) {
            $query->where('status', $status);
        }

        $rows = $query->select();

        $list = [];
        foreach ($rows ?: [] as $r) {
            $boxId = (int) $r['box_id'];
            $place = isset($placeMap[$boxId]) ? $placeMap[$boxId] : $this->emptyPlace($boxId);
            $pos   = $this->formatPlace($place);

            // 位置筛选：按展示串匹配，用户看到什么就能搜什么
            if ($position !== '' && mb_stripos($pos, $position) === false) {
                continue;
            }

            $list[] = [
                'id'             => (int) $r['id'],
                'source'         => 'manual',
                'source_text'    => '纸质档案',
                'archive_no'     => (string) $r['archive_no'],
                'archive_name'   => (string) $r['archive_name'],
                'page_count'     => (int) $r['page_count'],
                'box_id'         => $boxId,
                'box_no'         => $place['box_no'],
                'box_name'       => $place['box_name'],
                'place'          => $pos,
                'place_detail'   => $this->formatPlaceDetail($place),
                'status'         => (string) $r['status'],
                'status_text'    => $this->statusText((string) $r['status']),
                'can_edit'       => ($r['status'] === self::STATUS_DESTROYED || $r['status'] === self::STATUS_BORROWED) ? 0 : 1,
                'can_destroy'    => ($r['status'] === self::STATUS_DESTROYED || $r['status'] === self::STATUS_BORROWED) ? 0 : 1,
                'create_user_name'  => (string) $r['create_user_name'],
                'create_time'       => (string) $r['create_time'],
                'update_user_name'  => (string) $r['update_user_name'],
                'update_time'       => (string) ($r['update_time'] ?: ''),
                'destroy_user_name' => (string) $r['destroy_user_name'],
                'destroy_time'      => (string) ($r['destroy_time'] ?: ''),
                'destroy_reason'    => (string) $r['destroy_reason'],
                // 文件归档数据才有的字段，手工档案保持为空，前端统一渲染
                'draft_id'       => 0,
                'doc_version'    => '',
                'copy_count'     => 0,
                'remark'         => '',
            ];
        }

        return $list;
    }

    /**
     * 文件回收模块归档进档案盒的数据（需求 5）
     *
     * 归档记录按「份」存储：一个文件的 3 份纸质副本是 3 条记录，
     * 这里按 draft_id 聚合成「一份档案」，页数取该文件各副本的页码并集，
     * 与档案管理里「页数」的业务含义（这本档案一共多少页）保持一致。
     *
     * @param string $keyword
     * @param string $status
     * @param string $position
     * @param array  $placeMap
     * @param array  $manualNos 手工登记过的档案编号（archive_no => true）
     * @return array
     */
    private function docArchiveRows($keyword, $status, $position, array $placeMap, array $manualNos)
    {
        try {
            $logs = Db::name(self::ARCHIVE_LOG_TABLE)
                ->order('id asc')
                ->field('id, draft_id, doc_code, doc_name, doc_version, box_id, box_no, box_name, page_no, archive_time, archive_user_name')
                ->select();
        } catch (\Exception $e) {
            // 归档表尚未建立时，列表只展示手工登记的档案
            return [];
        }

        // 文件级销毁登记：批量取出，避免逐行查询
        $destroyMap = [];
        try {
            $drafts = Db::name(self::DESTROY_LOG_TABLE)
                ->field('draft_id, destroy_user_name, destroy_time, remark')
                ->select();
            foreach ($drafts ?: [] as $d) {
                $destroyMap[(int) $d['draft_id']] = $d;
            }
        } catch (\Exception $e) {
            $destroyMap = [];
        }

        // 文件归档档案的「已出借」状态由借阅表派生（待归还 = 已出借，不含超时已归还）
        $borrowedSet = [];
        try {
            $borrowedSet = array_flip(\app\dms\service\ArchiveBorrowFlowService::borrowedDocDraftIds());
        } catch (\Exception $e) {
            $borrowedSet = [];
        }

        $map = [];
        foreach ($logs ?: [] as $r) {
            $draftId = (int) $r['draft_id'];
            if (!isset($map[$draftId])) {
                $map[$draftId] = [
                    'id'                => $draftId,
                    'draft_id'          => $draftId,
                    'doc_code'          => (string) $r['doc_code'],
                    // 名称先取归档时的冗余值，主表能查到时再以主表为准
                    'doc_name'          => $this->docName($draftId, (string) $r['doc_name']),
                    'doc_version'       => (string) $r['doc_version'],
                    'box_id'            => (int) $r['box_id'],
                    'box_no'            => (string) $r['box_no'],
                    'box_name'          => (string) $r['box_name'],
                    'pages'             => [],
                    'copy_count'        => 0,
                    'create_time'       => (string) $r['archive_time'],
                    'create_user_name'  => (string) $r['archive_user_name'],
                ];
            }
            $map[$draftId]['copy_count']++;
            if ((int) $r['page_no'] > 0) {
                $map[$draftId]['pages'][(int) $r['page_no']] = true;
            }
            // 多次归档（分几次往盒子里放）时，以最近一次时间为准；
            // 同一文件分几次归档到不同盒子时，位置以最近一次归档的盒子为准
            if ((string) $r['archive_time'] >= $map[$draftId]['create_time']) {
                $map[$draftId]['create_time']      = (string) $r['archive_time'];
                $map[$draftId]['create_user_name'] = (string) $r['archive_user_name'];
                $map[$draftId]['box_id']           = (int) $r['box_id'];
                $map[$draftId]['box_no']           = (string) $r['box_no'];
                $map[$draftId]['box_name']         = (string) $r['box_name'];
            }
        }

        $list = [];
        foreach ($map as $draftId => $d) {
            $place = isset($placeMap[$d['box_id']]) ? $placeMap[$d['box_id']] : $this->emptyPlace($d['box_id']);
            $pos   = $this->formatPlace($place);

            // 同一份文件可能归档到不同盒子里，以归档记录中的盒号兜底，避免位置显示为空
            if ($place['box_no'] === '' && $d['box_no'] !== '') {
                $pos = $d['box_no'] . '（未放入档案柜）';
            }

            if ($keyword !== ''
                && mb_stripos($d['doc_code'] . ' ' . $d['doc_name'] . ' ' . $d['doc_version'], $keyword) === false) {
                continue;
            }
            if ($position !== '' && mb_stripos($pos, $position) === false) {
                continue;
            }

            $isDestroyed = isset($destroyMap[$draftId]);
            $isBorrowed  = isset($borrowedSet[$draftId]);
            if ($isDestroyed) {
                $finalStatus = self::STATUS_DESTROYED;
            } elseif ($isBorrowed) {
                $finalStatus = self::STATUS_BORROWED;
            } else {
                $finalStatus = self::STATUS_IN_STOCK;
            }
            if ($status === self::STATUS_IN_STOCK && ($isDestroyed || $isBorrowed)) {
                continue;
            }
            if ($status === self::STATUS_BORROWED && !$isBorrowed) {
                continue;
            }
            if ($status === self::STATUS_DESTROYED && !$isDestroyed) {
                continue;
            }

            $destroy = $isDestroyed ? $destroyMap[$draftId] : null;

            $list[] = [
                'id'             => $draftId,
                'source'         => 'doc',
                'source_text'    => '文件归档',
                'archive_no'     => $d['doc_code'],
                'archive_name'   => $d['doc_name'],
                'page_count'     => count($d['pages']),
                'box_id'         => $d['box_id'],
                'box_no'         => $place['box_no'] !== '' ? $place['box_no'] : $d['box_no'],
                'box_name'       => $place['box_name'] !== '' ? $place['box_name'] : $d['box_name'],
                'place'          => $pos,
                'place_detail'   => $this->formatPlaceDetail($place),
                'status'         => $finalStatus,
                'status_text'    => $this->statusText($finalStatus),
                // 归档数据由文件回收模块维护，这里不提供编辑
                'can_edit'       => 0,
                'can_destroy'    => ($isDestroyed || $isBorrowed) ? 0 : 1,
                'create_user_name'  => $d['create_user_name'],
                'create_time'       => $d['create_time'],
                'update_user_name'  => '',
                'update_time'       => '',
                'destroy_user_name' => $destroy ? (string) $destroy['destroy_user_name'] : '',
                'destroy_time'      => $destroy ? (string) $destroy['destroy_time'] : '',
                'destroy_reason'    => $destroy ? (string) $destroy['remark'] : '',
                'draft_id'       => $draftId,
                'doc_version'    => $d['doc_version'],
                'copy_count'     => $d['copy_count'],
                'remark'         => isset($manualNos[$d['doc_code']]) ? '同编号档案已手工登记' : '',
            ];
        }

        return $list;
    }

    /**
     * 文件名称：以受控文件主表为准，主表取不到时退回归档记录里的冗余名称
     *
     * @param int    $draftId
     * @param string $fallback
     * @return string
     */
    private function docName($draftId, $fallback = '')
    {
        static $cache = [];
        $draftId = (int) $draftId;
        if (array_key_exists($draftId, $cache)) {
            return $cache[$draftId] !== '' ? $cache[$draftId] : $fallback;
        }
        try {
            $name = (string) Db::name(self::DRAFT_TABLE)->where('id', $draftId)->value('doc_name');
        } catch (\Exception $e) {
            $name = '';
        }
        $cache[$draftId] = $name;
        return $name !== '' ? $name : $fallback;
    }

    // ========================================================================
    // 所在位置（下拉数据源）
    // ========================================================================

    /**
     * 所在位置候选：数据来源于档案盒（/dms/archive_box/index）
     *
     * GET /dms/archive_box/getList?keyword=
     *
     * 每个档案盒给出「柜号-层-位」的物理位置与盒内已归档份数，
     * 前端下拉据此展示，选中后把 box_id 一并提交，位置由盒子的放置情况决定。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function boxes(Request $request)
    {
        $keyword = trim((string) $request->param('keyword', ''));

        $query = Db::name(self::BOX_TABLE);
        if ($keyword !== '') {
            $query->where('box_no|box_name', 'like', '%' . $keyword . '%');
        }
        $rows = $query->order('id asc')->field('id, box_no, box_name, expire_date, remark')->select();

        $placeMap = $this->boxPlaceMap();
        $today = date('Y-m-d');

        $list = [];
        foreach ($rows ?: [] as $b) {
            $boxId = (int) $b['id'];
            $place = isset($placeMap[$boxId]) ? $placeMap[$boxId] : $this->emptyPlace($boxId);
            $list[] = [
                'id'         => $boxId,
                'box_no'     => (string) $b['box_no'],
                'box_name'   => (string) $b['box_name'],
                'placed'     => $place['placed'] ? 1 : 0,
                'place'      => $this->formatPlace($place),
                'place_detail' => $this->formatPlaceDetail($place),
                'cabinet_no' => $place['cabinet_no'],
                'layer_no'   => $place['layer_no'],
                'slot_no'    => $place['slot_no'],
                'is_expired' => (!empty($b['expire_date']) && (string) $b['expire_date'] < $today) ? 1 : 0,
                'remark'     => (string) $b['remark'],
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 编辑弹窗回填：某档案的登记信息
     *
     * GET /dms/archive_file/detail?id=
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function detail(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案ID']);
        }

        $row = Db::name(self::FILE_TABLE)->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '档案不存在或已删除']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'id'           => (int) $row['id'],
                'archive_no'   => (string) $row['archive_no'],
                'archive_name' => (string) $row['archive_name'],
                'page_count'   => (int) $row['page_count'],
                'box_id'       => (int) $row['box_id'],
                'status'       => (string) $row['status'],
                'status_text'  => $this->statusText((string) $row['status']),
            ],
        ]);
    }

    // ========================================================================
    // 新增 / 编辑
    // ========================================================================

    /**
     * 新增 / 编辑纸质档案
     *
     * POST /dms/archive_file/save { id?, archive_no, archive_name, page_count, box_id }
     *
     * id 为空即新增；带 id 则是编辑（仅允许编辑「在库」的档案，
     * 已销毁的档案属于历史留痕，不允许再改，避免台账被事后改写）。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function save(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id            = (int) $request->param('id', 0, 'intval');
        $archiveNo     = trim((string) $request->param('archive_no', ''));
        $archiveName   = trim((string) $request->param('archive_name', ''));
        $pageInput     = trim((string) $request->param('page_count', ''));
        $boxId         = (int) $request->param('box_id', 0, 'intval');

        // ---------- 档案编号 ----------
        if ($archiveNo === '') {
            return json(['code' => 400, 'msg' => '请输入档案编号']);
        }
        if (mb_strlen($archiveNo, 'UTF-8') > 100) {
            return json(['code' => 400, 'msg' => '档案编号不能超过 100 个字符']);
        }

        // ---------- 档案名称 ----------
        if ($archiveName === '') {
            return json(['code' => 400, 'msg' => '请输入档案名称']);
        }
        if (mb_strlen($archiveName, 'UTF-8') > 500) {
            return json(['code' => 400, 'msg' => '档案名称不能超过 500 个字符']);
        }

        // ---------- 档案页数：必须是正整数 ----------
        if ($pageInput === '') {
            return json(['code' => 400, 'msg' => '请输入档案页数']);
        }
        if (!preg_match('/^\d+$/', $pageInput) || (int) $pageInput <= 0) {
            return json(['code' => 400, 'msg' => '档案页数必须为正整数']);
        }
        $pageCount = (int) $pageInput;
        if ($pageCount > self::MAX_PAGE_COUNT) {
            return json(['code' => 400, 'msg' => '档案页数不能超过 ' . self::MAX_PAGE_COUNT]);
        }

        // ---------- 所在位置：必须是已存在的档案盒 ----------
        if ($boxId <= 0) {
            return json(['code' => 400, 'msg' => '请选择所在位置']);
        }
        $box = Db::name(self::BOX_TABLE)->where('id', $boxId)->find();
        if (!$box) {
            return json(['code' => 400, 'msg' => '所选所在位置不存在，请刷新后重新选择']);
        }

        // ---------- 编号唯一性（编辑时排除自身） ----------
        if ($this->archiveNoExists($archiveNo, $id)) {
            return json(['code' => 400, 'msg' => '档案编号「' . $archiveNo . '」已存在，请更换']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        // ---------- 编辑 ----------
        if ($id > 0) {
            $row = Db::name(self::FILE_TABLE)->where('id', $id)->find();
            if (!$row) {
                return json(['code' => 404, 'msg' => '档案不存在或已删除']);
            }
            if ($row['status'] === self::STATUS_DESTROYED) {
                return json(['code' => 400, 'msg' => '该档案已销毁，不能再编辑']);
            }

            try {
                Db::name(self::FILE_TABLE)->where('id', $id)->update([
                    'archive_no'       => $archiveNo,
                    'archive_name'     => $archiveName,
                    'page_count'       => $pageCount,
                    'box_id'           => $boxId,
                    'update_time'      => $now,
                    'update_user_name' => $userName,
                ]);
            } catch (\Exception $e) {
                if ($this->archiveNoExists($archiveNo, $id)) {
                    return json(['code' => 400, 'msg' => '档案编号「' . $archiveNo . '」已存在，请更换']);
                }
                return json(['code' => 500, 'msg' => '保存失败：' . $e->getMessage()]);
            }

            return json([
                'code' => 200,
                'msg'  => '保存成功',
                'data' => ['id' => $id],
            ]);
        }

        // ---------- 新增：默认状态「在库」 ----------
        try {
            $newId = Db::name(self::FILE_TABLE)->insertGetId([
                'archive_no'       => $archiveNo,
                'archive_name'     => $archiveName,
                'page_count'       => $pageCount,
                'box_id'           => $boxId,
                'status'           => self::STATUS_IN_STOCK,
                'create_user_id'   => $userId,
                'create_user_name' => $userName,
                'create_time'      => $now,
                'update_time'      => $now,
                'update_user_name' => $userName,
            ]);
        } catch (\Exception $e) {
            // uk_archive_no 唯一键兜底：并发下另一请求已先写入同一编号
            if ($this->archiveNoExists($archiveNo, 0)) {
                return json(['code' => 400, 'msg' => '档案编号「' . $archiveNo . '」已存在，请更换']);
            }
            return json(['code' => 500, 'msg' => '保存失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '保存成功',
            'data' => [
                'id'         => (int) $newId,
                'archive_no' => $archiveNo,
                'status'     => self::STATUS_IN_STOCK,
                'status_text'=> '在库',
            ],
        ]);
    }

    // ========================================================================
    // 销毁
    // ========================================================================

    /**
     * 档案销毁
     *
     * POST /dms/archive_file/destroy { id?, source, draft_id?, archive_no, reason }
     *
     * 销毁是不可逆动作，需二次确认：用户必须原样输入档案编号，
     * 避免点错行把另一份档案的台账登记成已销毁。
     *
     *   · 手工登记的纸质档案（source=manual）：状态置为「已销毁」，保留登记信息；
     *   · 文件归档数据（source=doc）：写入文件纸质副本销毁日志，
     *     与「文件回收」模块的销毁登记同一张表，两处状态天然一致。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function destroy(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id         = (int) $request->param('id', 0, 'intval');
        $source     = trim((string) $request->param('source', 'manual'));
        $draftId    = (int) $request->param('draft_id', 0, 'intval');
        $inputNo    = trim((string) $request->param('archive_no', ''));
        $reason     = trim((string) $request->param('reason', ''));

        if ($inputNo === '') {
            return json(['code' => 400, 'msg' => '请输入档案编号以确认销毁']);
        }
        if (mb_strlen($reason, 'UTF-8') > 500) {
            return json(['code' => 400, 'msg' => '销毁原因不能超过 500 个字符']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        if ($source === 'doc') {
            return $this->destroyDocArchive($draftId, $inputNo, $userId, $userName, $reason, $now);
        }

        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案ID']);
        }

        $row = Db::name(self::FILE_TABLE)->where('id', $id)->find();
        if (!$row) {
            return json(['code' => 404, 'msg' => '档案不存在或已删除']);
        }
        if (strcasecmp($inputNo, trim((string) $row['archive_no'])) !== 0) {
            return json(['code' => 400, 'msg' => '档案编号与当前档案不一致，请核对后重新输入']);
        }
        if ($row['status'] === self::STATUS_DESTROYED) {
            return json(['code' => 400, 'msg' => '该档案已完成销毁登记，请勿重复操作']);
        }

        Db::name(self::FILE_TABLE)->where('id', $id)->update([
            'status'            => self::STATUS_DESTROYED,
            'destroy_user_id'   => $userId,
            'destroy_user_name' => $userName,
            'destroy_time'      => $now,
            'destroy_reason'    => $reason,
            'update_time'       => $now,
            'update_user_name'  => $userName,
        ]);

        return json([
            'code' => 200,
            'msg'  => '销毁登记成功',
            'data' => [
                'status'            => self::STATUS_DESTROYED,
                'status_text'       => '已销毁',
                'destroy_user_name' => $userName,
                'destroy_time'      => $now,
            ],
        ]);
    }

    /**
     * 销毁「文件归档」来源的档案（落到文件销毁日志，与文件回收模块共用）
     *
     * @param int    $draftId
     * @param string $inputNo
     * @param int    $userId
     * @param string $userName
     * @param string $reason
     * @param string $now
     * @return \think\response\Json
     */
    private function destroyDocArchive($draftId, $inputNo, $userId, $userName, $reason, $now)
    {
        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文件ID']);
        }

        $log = Db::name(self::ARCHIVE_LOG_TABLE)
            ->where('draft_id', $draftId)
            ->order('id asc')
            ->find();
        if (!$log) {
            return json(['code' => 404, 'msg' => '该归档记录不存在或已被移除']);
        }

        $docCode = trim((string) $log['doc_code']);
        if (strcasecmp($inputNo, $docCode) !== 0) {
            return json(['code' => 400, 'msg' => '档案编号与当前档案不一致，请核对后重新输入']);
        }

        $exists = Db::name(self::DESTROY_LOG_TABLE)->where('draft_id', $draftId)->find();
        if ($exists) {
            return json(['code' => 400, 'msg' => '该文件已完成纸质销毁登记，请勿重复操作']);
        }

        try {
            Db::name(self::DESTROY_LOG_TABLE)->insert([
                'draft_id'          => $draftId,
                'doc_code'          => $docCode,
                'doc_name'          => $this->docName($draftId, (string) $log['doc_name']),
                'doc_version'       => (string) $log['doc_version'],
                'destroy_user_id'   => $userId,
                'destroy_user_name' => $userName,
                'destroy_time'      => $now,
                'remark'            => $reason,
                'create_time'       => $now,
            ]);
        } catch (\Exception $e) {
            if (Db::name(self::DESTROY_LOG_TABLE)->where('draft_id', $draftId)->find()) {
                return json(['code' => 400, 'msg' => '该文件已完成纸质销毁登记，请勿重复操作']);
            }
            return json(['code' => 500, 'msg' => '销毁登记失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '销毁登记成功',
            'data' => [
                'status'            => self::STATUS_DESTROYED,
                'status_text'       => '已销毁',
                'destroy_user_name' => $userName,
                'destroy_time'      => $now,
            ],
        ]);
    }

    /**
     * 当前登录用户（销毁弹窗展示「将以谁的身份登记销毁」）
     *
     * GET /dms/archive_file/current_user
     *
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

    // ========================================================================
    // 内部工具
    // ========================================================================

    /**
     * 档案状态文案（在库 / 已出借 / 已销毁）
     *
     * @param string $status
     * @return string
     */
    private function statusText($status)
    {
        switch ($status) {
            case self::STATUS_BORROWED:
                return '已出借';
            case self::STATUS_DESTROYED:
                return '已销毁';
            default:
                return '在库';
        }
    }

    /**
     * 档案盒编号是否已被占用
     *
     * 口径：手工登记的档案编号不可重复（表唯一键）；
     * 同时排除文件归档数据已占用的编号，避免两个来源出现同号档案时无法区分。
     *
     * @param string $archiveNo
     * @param int    $excludeId
     * @return bool
     */
    private function archiveNoExists($archiveNo, $excludeId = 0)
    {
        $query = Db::name(self::FILE_TABLE)->where('archive_no', $archiveNo);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        if ($query->count()) {
            return true;
        }

        try {
            $docHit = Db::name(self::ARCHIVE_LOG_TABLE)->where('doc_code', $archiveNo)->count();
        } catch (\Exception $e) {
            $docHit = 0;
        }
        return (bool) $docHit;
    }

    /**
     * 手工登记档案的编号集合（用于标注归档数据与手工档案同号）
     *
     * @return array archive_no => true
     */
    private function manualArchiveNoMap()
    {
        $map = [];
        try {
            $rows = Db::name(self::FILE_TABLE)->column('archive_no');
            foreach ($rows ?: [] as $v) {
                $map[(string) $v] = true;
            }
        } catch (\Exception $e) {
            $map = [];
        }
        return $map;
    }

    /**
     * 批量取出档案盒的物理位置（柜号 / 层 / 位）
     *
     * @return array box_id => place
     */
    private function boxPlaceMap()
    {
        $map = [];

        try {
            $slots = Db::name(self::SLOT_TABLE)
                ->where('box_id', '>', 0)
                ->field('box_id, cabinet_id, layer_no, slot_no')
                ->select();
        } catch (\Exception $e) {
            $slots = [];
        }

        if (empty($slots)) {
            return $map;
        }

        $cabinetNos = Db::name(self::CABINET_TABLE)->column('cabinet_no', 'id');
        $boxIds = [];
        foreach ($slots as $s) {
            $boxIds[(int) $s['box_id']] = true;
        }
        $boxes = Db::name(self::BOX_TABLE)
            ->whereIn('id', array_keys($boxIds))
            ->field('id, box_no, box_name')
            ->select();
        $boxMap = [];
        foreach ($boxes ?: [] as $b) {
            $boxMap[(int) $b['id']] = $b;
        }

        foreach ($slots as $s) {
            $boxId = (int) $s['box_id'];
            $cid   = (int) $s['cabinet_id'];
            $map[$boxId] = [
                'box_id'     => $boxId,
                'box_no'     => isset($boxMap[$boxId]) ? (string) $boxMap[$boxId]['box_no'] : '',
                'box_name'   => isset($boxMap[$boxId]) ? (string) $boxMap[$boxId]['box_name'] : '',
                'placed'     => true,
                'cabinet_id' => $cid,
                'cabinet_no' => isset($cabinetNos[$cid]) ? (string) $cabinetNos[$cid] : '',
                'layer_no'   => (int) $s['layer_no'],
                'slot_no'    => (int) $s['slot_no'],
            ];
        }

        return $map;
    }

    /**
     * 档案盒尚未放入档案柜时的占位位置
     *
     * @param int $boxId
     * @return array
     */
    private function emptyPlace($boxId)
    {
        $boxNo = '';
        $boxName = '';
        if ($boxId > 0) {
            try {
                $box = Db::name(self::BOX_TABLE)->where('id', $boxId)->field('box_no, box_name')->find();
                if ($box) {
                    $boxNo   = (string) $box['box_no'];
                    $boxName = (string) $box['box_name'];
                }
            } catch (\Exception $e) {
                $boxNo = '';
            }
        }

        return [
            'box_id'     => (int) $boxId,
            'box_no'     => $boxNo,
            'box_name'   => $boxName,
            'placed'     => false,
            'cabinet_id' => 0,
            'cabinet_no' => '',
            'layer_no'   => 0,
            'slot_no'    => 0,
        ];
    }

    /**
     * 位置展示串：柜号-层位（如 A-01-5-6）；未入柜时提示档案盒未放入档案柜
     *
     * @param array $place
     * @return string
     */
    private function formatPlace(array $place)
    {
        if ($place['box_no'] === '') {
            return '—';
        }
        if (!$place['placed'] || $place['cabinet_no'] === '') {
            return $place['box_no'] . '（未放入档案柜）';
        }
        return $place['cabinet_no'] . '-' . $place['layer_no'] . '-' . $place['slot_no'];
    }

    /**
     * 位置补充说明：档案盒编号 + 名称 + 柜内层位
     *
     * @param array $place
     * @return string
     */
    private function formatPlaceDetail(array $place)
    {
        if ($place['box_no'] === '') {
            return '';
        }
        $text = $place['box_no'];
        if ($place['box_name'] !== '') {
            $text .= ' ' . $place['box_name'];
        }
        if ($place['placed'] && $place['cabinet_no'] !== '') {
            $text .= '（' . $place['cabinet_no'] . ' 第 ' . $place['layer_no'] . ' 层第 ' . $place['slot_no'] . ' 位）';
        }
        return $text;
    }
}
