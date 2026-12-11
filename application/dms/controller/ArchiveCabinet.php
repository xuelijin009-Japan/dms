<?php
namespace app\dms\controller;

use think\Request;
use think\Db;

/**
 * 档案管理 —— 档案柜 / 层 / 格
 *
 * 业务口径：
 *   · 一个档案柜由「层数 × 每层位数」定义容量；
 *   · 保存档案柜时按层数与每层位数**自动展开**生成层记录与格记录，
 *     使后续档案盒、档案能按「第几层第几格」精确定位，而不必每次现算；
 *   · 档案柜编号全局唯一，重复直接拒绝，避免两个柜子显示同一编号。
 *
 * Class ArchiveCabinet
 * @package app\dms\controller
 */
class ArchiveCabinet extends Base
{
    /** 档案柜表（不含前缀） */
    const CABINET_TABLE = 'dms_archive_cabinet';

    /** 层表 */
    const LAYER_TABLE = 'dms_archive_cabinet_layer';

    /** 格表 */
    const SLOT_TABLE = 'dms_archive_cabinet_slot';

    /** 档案盒表 */
    const BOX_TABLE = 'dms_archive_box';

    /** 纸质档案归档记录表（文件回收模块写入） */
    const ARCHIVE_LOG_TABLE = 'dms_doc_archive_log';

    /** 手工登记的纸质档案（档案管理模块写入，box_id 指向所在档案盒） */
    const ARCHIVE_FILE_TABLE = 'dms_archive_file';

    /** 层数 / 每层位数的合理上限：防止误输入导致一次性生成海量记录 */
    const MAX_LAYER = 100;

    const MAX_SLOT  = 500;

    /**
     * 档案柜管理页面
     */
    public function index()
    {
        return $this->fetch('archive_cabinet/index');
    }

    /**
     * 放置档案盒 · 3D 可视化页面
     *
     * GET /dms/archive_cabinet/place?id=
     *
     * 页面本身不带数据，进入后由前端调 place_data 拉取柜/层/位与档案盒，
     * 这样页面可被浏览器缓存，数据永远是最新的。
     */
    public function place(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            $this->redirect('dms/archive_cabinet/index');
        }

        $cabinet = Db::name(self::CABINET_TABLE)->where('id', $id)->find();
        if (!$cabinet) {
            $this->redirect('dms/archive_cabinet/index');
        }

        // 放置页依赖 Three.js 渲染 3D 柜体与档案盒，使用本地静态文件（不走 CDN，避免内网无外网时白屏）
        $this->assign([
            'cabinet_id' => (int) $cabinet['id'],
            'cabinet_no' => (string) $cabinet['cabinet_no'],
        ]);

        return $this->fetch('archive_cabinet/place');
    }

    /**
     * 档案柜列表（含层/格统计）
     *
     * GET /dms/archive_cabinet/getList?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = Db::name(self::CABINET_TABLE);
        if ($keyword !== '') {
            $query->where('cabinet_no|remark', 'like', '%' . $keyword . '%');
        }

        $rows = $query->order('id desc')->select();

        $list = [];
        foreach ($rows ?: [] as $r) {
            $cabinetId = (int) $r['id'];

            // 实际生成的层/格数量，用于识别「配置数与实际数不一致」的历史脏数据
            $layerCnt = (int) Db::name(self::LAYER_TABLE)->where('cabinet_id', $cabinetId)->count();
            $slotCnt  = (int) Db::name(self::SLOT_TABLE)->where('cabinet_id', $cabinetId)->count();

            $list[] = [
                'id'                => $cabinetId,
                'cabinet_no'        => (string) $r['cabinet_no'],
                'layer_count'       => (int) $r['layer_count'],
                'slot_per_layer'    => (int) $r['slot_per_layer'],
                'capacity'          => (int) $r['layer_count'] * (int) $r['slot_per_layer'],
                'remark'            => (string) $r['remark'],
                'actual_layer_cnt'  => $layerCnt,
                'actual_slot_cnt'   => $slotCnt,
                'create_user_name'  => (string) $r['create_user_name'],
                'create_time'       => (string) $r['create_time'],
                'update_time'       => (string) $r['update_time'],
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 档案柜详情（含层与格）
     *
     * GET /dms/archive_cabinet/detail?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function detail(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案柜ID']);
        }

        $cabinet = Db::name(self::CABINET_TABLE)->where('id', $id)->find();
        if (!$cabinet) {
            return json(['code' => 404, 'msg' => '档案柜不存在']);
        }

        $layers = Db::name(self::LAYER_TABLE)
            ->where('cabinet_id', $id)
            ->order('layer_no asc')
            ->select();

        $slots = Db::name(self::SLOT_TABLE)
            ->where('cabinet_id', $id)
            ->order('layer_no asc, slot_no asc')
            ->select();

        // 已放置的档案盒，一次性取出用于回填盒子编号/名称
        $boxMap = $this->loadBoxMap($slots);

        // 按层号归集格，前端可直接渲染「第N层：格1、格2…」
        $slotMap = [];
        foreach ($slots ?: [] as $s) {
            $boxId = isset($s['box_id']) ? (int) $s['box_id'] : 0;
            $box   = ($boxId > 0 && isset($boxMap[$boxId])) ? $boxMap[$boxId] : null;

            $slotMap[(int) $s['layer_no']][] = [
                'id'         => (int) $s['id'],
                'slot_no'    => (int) $s['slot_no'],
                // 放置的档案盒：空位时 box_id = 0
                'box_id'     => $box ? $boxId : 0,
                'box_no'     => $box ? $box['box_no'] : '',
                'box_name'   => $box ? $box['box_name'] : '',
                'place_time' => (!empty($s['box_place_time'])) ? (string) $s['box_place_time'] : '',
                'place_user' => (string) (isset($s['box_place_user_name']) ? $s['box_place_user_name'] : ''),
            ];
        }

        $layerList = [];
        foreach ($layers ?: [] as $l) {
            $ln = (int) $l['layer_no'];
            $layerList[] = [
                'id'         => (int) $l['id'],
                'layer_no'   => $ln,
                'slot_count' => (int) $l['slot_count'],
                'slots'      => isset($slotMap[$ln]) ? $slotMap[$ln] : [],
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'id'             => (int) $cabinet['id'],
                'cabinet_no'     => (string) $cabinet['cabinet_no'],
                'layer_count'    => (int) $cabinet['layer_count'],
                'slot_per_layer' => (int) $cabinet['slot_per_layer'],
                'capacity'       => (int) $cabinet['layer_count'] * (int) $cabinet['slot_per_layer'],
                'placed_count'   => count($boxMap),
                'remark'         => (string) $cabinet['remark'],
                'layers'         => $layerList,
            ],
        ]);
    }

    /**
     * 3D 放置页所需数据：柜的层/位布局 + 已放置档案盒 + 可选档案盒清单
     *
     * GET /dms/archive_cabinet/place_data?id=
     *
     * 与 detail 的区别：detail 面向「层格明细」弹窗，只给格号；
     * 本接口面向 3D 场景，额外返回每个位的放置状态、未放置的档案盒候选、
     * 以及已放置的档案盒所在位置，前端一次请求即可完整渲染。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function placeData(Request $request)
    {
        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案柜ID']);
        }

        $cabinet = Db::name(self::CABINET_TABLE)->where('id', $id)->find();
        if (!$cabinet) {
            return json(['code' => 404, 'msg' => '档案柜不存在']);
        }

        // ---------- 层与位 ----------
        $labels = $this->buildLabels($id, (int) $cabinet['layer_count'], (int) $cabinet['slot_per_layer']);

        $slots = Db::name(self::SLOT_TABLE)
            ->where('cabinet_id', $id)
            ->order('layer_no asc, slot_no asc')
            ->select();

        $boxMap  = $this->loadBoxMap($slots);
        $placedCnt = 0;
        $slotList = [];
        foreach ($slots ?: [] as $s) {
            $boxId = isset($s['box_id']) ? (int) $s['box_id'] : 0;
            $box   = ($boxId > 0 && isset($boxMap[$boxId])) ? $boxMap[$boxId] : null;
            if ($box) {
                $placedCnt++;
            }

            $slotList[] = [
                'id'         => (int) $s['id'],
                'layer_no'   => (int) $s['layer_no'],
                'slot_no'    => (int) $s['slot_no'],
                'label'      => isset($labels[(int) $s['layer_no'] . '-' . (int) $s['slot_no']])
                    ? $labels[(int) $s['layer_no'] . '-' . (int) $s['slot_no']] : '',
                'box_id'     => $box ? $boxId : 0,
                'box_no'     => $box ? $box['box_no'] : '',
                'box_name'   => $box ? $box['box_name'] : '',
                'box_color'  => $box ? $box['color'] : '',
                'place_time' => (!empty($s['box_place_time'])) ? (string) $s['box_place_time'] : '',
                'place_user' => (string) (isset($s['box_place_user_name']) ? $s['box_place_user_name'] : ''),
            ];
        }

        // ---------- 全库档案盒（标注是否已放置、放在哪个柜的哪一位） ----------
        $boxes = Db::name(self::BOX_TABLE)->order('id asc')->select();
        $placement = Db::name(self::SLOT_TABLE)
            ->where('box_id', '>', 0)
            ->field('box_id, cabinet_id, layer_no, slot_no')
            ->select();

        $cabinetNoMap = Db::name(self::CABINET_TABLE)->column('cabinet_no', 'id');
        $placedMap = [];
        foreach ($placement ?: [] as $p) {
            $bid = (int) $p['box_id'];
            $cid = (int) $p['cabinet_id'];
            $placedMap[$bid] = [
                'cabinet_id'   => $cid,
                'cabinet_no'   => isset($cabinetNoMap[$cid]) ? (string) $cabinetNoMap[$cid] : '',
                'layer_no'     => (int) $p['layer_no'],
                'slot_no'      => (int) $p['slot_no'],
            ];
        }

        $boxList = [];
        $boxIds = [];
        foreach ($boxes ?: [] as $b) {
            $boxIds[] = (int) $b['id'];
        }
        // 盒内已归档纸质档案的统计：一次批量取出，避免逐盒查询
        $archiveStat = $this->boxArchiveStat($boxIds);

        foreach ($boxes ?: [] as $b) {
            $bid = (int) $b['id'];
            $stat = isset($archiveStat[$bid]) ? $archiveStat[$bid] : ['doc_count' => 0, 'copy_count' => 0];
            $boxList[] = [
                'id'       => $bid,
                'box_no'   => (string) $b['box_no'],
                'box_name' => (string) $b['box_name'],
                'color'    => $this->boxColor($bid),
                // 已放置的不能重复放置：前端据此置灰
                'placed'   => isset($placedMap[$bid]) ? 1 : 0,
                'placed_in' => isset($placedMap[$bid]) ? $placedMap[$bid] : null,
                // 盒内已归档的纸质档案：文件数 / 份数，供 3D 盒面与点击弹窗展示
                'doc_count' => $stat['doc_count'],
                'copy_count'=> $stat['copy_count'],
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'cabinet' => [
                    'id'             => (int) $cabinet['id'],
                    'cabinet_no'     => (string) $cabinet['cabinet_no'],
                    'layer_count'    => (int) $cabinet['layer_count'],
                    'slot_per_layer' => (int) $cabinet['slot_per_layer'],
                    'capacity'       => (int) $cabinet['layer_count'] * (int) $cabinet['slot_per_layer'],
                    'placed_count'   => $placedCnt,
                    'remark'         => (string) $cabinet['remark'],
                ],
                'slots'   => $slotList,
                'boxes'   => $boxList,
            ],
        ]);
    }

    /**
     * 在「位」上放置单个档案盒
     *
     * POST /dms/archive_cabinet/place_slot { cabinet_id, layer_no, slot_no, box_id }
     *
     * 校验口径：
     *   · 位必须存在且为空位——已占用的位直接拒绝，避免覆盖别人的放置结果；
     *   · 档案盒必须未被放置（uk_box 唯一键兜底并发）；
     *   · 同一柜同一位的并发放置靠「先查后更新 + 更新条件带 box_id IS NULL」两步兜底。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function placeSlot(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $cabinetId = (int) $request->param('cabinet_id', 0, 'intval');
        $layerNo   = (int) $request->param('layer_no', 0, 'intval');
        $slotNo    = (int) $request->param('slot_no', 0, 'intval');
        $boxId     = (int) $request->param('box_id', 0, 'intval');

        if ($cabinetId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案柜ID']);
        }
        if ($layerNo <= 0 || $slotNo <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少层号或位号']);
        }
        if ($boxId <= 0) {
            return json(['code' => 400, 'msg' => '请选择要放置的档案盒']);
        }

        $slot = Db::name(self::SLOT_TABLE)
            ->where('cabinet_id', $cabinetId)
            ->where('layer_no', $layerNo)
            ->where('slot_no', $slotNo)
            ->find();
        if (!$slot) {
            return json(['code' => 404, 'msg' => '该位置不存在，请刷新后重试']);
        }
        if (!empty($slot['box_id'])) {
            return json(['code' => 400, 'msg' => '该位置已被占用，请刷新后选择其他位置']);
        }

        $box = Db::name(self::BOX_TABLE)->where('id', $boxId)->find();
        if (!$box) {
            return json(['code' => 404, 'msg' => '档案盒不存在']);
        }

        $occupied = Db::name(self::SLOT_TABLE)->where('box_id', $boxId)->find();
        if ($occupied) {
            return json([
                'code' => 400,
                'msg'  => '档案盒「' . $box['box_no'] . '」已放置在第 ' . (int) $occupied['layer_no']
                    . ' 层第 ' . (int) $occupied['slot_no'] . ' 位，不能重复放置',
            ]);
        }

        $now      = date('Y-m-d H:i:s');
        $userName = $this->getRealname() ?: $this->getUsername();

        try {
            // 更新条件带上 box_id IS NULL，防止人与并发请求之间被抢占
            $affected = Db::name(self::SLOT_TABLE)
                ->where('id', (int) $slot['id'])
                ->where('box_id', null)
                ->update([
                    'box_id'              => $boxId,
                    'box_place_user_id'   => (int) $this->getUserId(),
                    'box_place_user_name' => (string) $userName,
                    'box_place_time'      => $now,
                ]);

            if (!$affected) {
                return json(['code' => 400, 'msg' => '该位置已被占用，请刷新后选择其他位置']);
            }
        } catch (\Exception $e) {
            // uk_box 唯一键冲突：盒子刚被别的请求放到别处
            return json(['code' => 400, 'msg' => '档案盒已被放置到其他位置，请刷新后重试']);
        }

        return json([
            'code' => 200,
            'msg'  => '放置成功',
            'data' => [
                'cabinet_id' => $cabinetId,
                'layer_no'   => $layerNo,
                'slot_no'    => $slotNo,
                'box_id'     => $boxId,
                'box_no'     => (string) $box['box_no'],
                'box_name'   => (string) $box['box_name'],
                'color'      => $this->boxColor($boxId),
                'place_time' => $now,
                'place_user' => (string) $userName,
            ],
        ]);
    }

    /**
     * 在「层」上批量放置档案盒（档案盒与空位随机匹配）
     *
     * POST /dms/archive_cabinet/place_layer { cabinet_id, layer_no, box_ids[]|box_ids(逗号串) }
     *
     * 规则：
     *   · 只在该层当前的「空位」中随机排序后依次落位；
     *   · 空位不足时，能放多少放多少，返回 placed / skipped 明细让用户知情；
     *   · 已放在别处的盒子跳过，不报错中断，保证批量操作尽量完成；
     *   · 整批在一个事务里完成，避免放到一半失败留下半层数据。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function placeLayer(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $cabinetId = (int) $request->param('cabinet_id', 0, 'intval');
        $layerNo   = (int) $request->param('layer_no', 0, 'intval');
        $boxIds    = $this->parseIdList($request->param('box_ids', []));

        if ($cabinetId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案柜ID']);
        }
        if ($layerNo <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少层号']);
        }
        if (empty($boxIds)) {
            return json(['code' => 400, 'msg' => '请选择要放置的档案盒']);
        }

        $layerSlots = Db::name(self::SLOT_TABLE)
            ->where('cabinet_id', $cabinetId)
            ->where('layer_no', $layerNo)
            ->order('slot_no asc')
            ->select();
        if (!$layerSlots) {
            return json(['code' => 404, 'msg' => '该层不存在，请刷新后重试']);
        }

        $emptySlots = [];
        foreach ($layerSlots as $s) {
            if (empty($s['box_id'])) {
                $emptySlots[] = $s;
            }
        }
        if (empty($emptySlots)) {
            return json(['code' => 400, 'msg' => '第 ' . $layerNo . ' 层已放满，没有空位可放置']);
        }

        // 只保留真实存在且尚未放置的档案盒
        $boxes = Db::name(self::BOX_TABLE)->whereIn('id', $boxIds)->select();
        $boxMap = [];
        foreach ($boxes ?: [] as $b) {
            $boxMap[(int) $b['id']] = $b;
        }
        $occupiedIds = Db::name(self::SLOT_TABLE)
            ->whereIn('box_id', $boxIds)
            ->column('box_id');
        $occupiedIds = array_flip(array_map('intval', $occupiedIds ?: []));

        $skipped = [];
        $candidates = [];
        foreach ($boxIds as $bid) {
            if (!isset($boxMap[$bid])) {
                $skipped[] = ['box_id' => $bid, 'reason' => '档案盒不存在'];
                continue;
            }
            if (isset($occupiedIds[$bid])) {
                $skipped[] = ['box_id' => $bid, 'reason' => '已在其他位置，跳过'];
                continue;
            }
            $candidates[] = $bid;
        }

        if (empty($candidates)) {
            return json(['code' => 400, 'msg' => '所选档案盒均已被放置，请刷新后重试']);
        }

        // ---------- 随机匹配：空位与档案盒各自随机打乱后一一对应 ----------
        shuffle($emptySlots);
        shuffle($candidates);

        $pairs = [];
        $n = min(count($emptySlots), count($candidates));
        for ($i = 0; $i < $n; $i++) {
            $pairs[] = [$emptySlots[$i], $candidates[$i]];
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = (string) ($this->getRealname() ?: $this->getUsername());

        Db::startTrans();
        try {
            $placed = [];
            foreach ($pairs as $pair) {
                $slot = $pair[0];
                $bid  = (int) $pair[1];

                $affected = Db::name(self::SLOT_TABLE)
                    ->where('id', (int) $slot['id'])
                    ->where('box_id', null)
                    ->update([
                        'box_id'              => $bid,
                        'box_place_user_id'   => $userId,
                        'box_place_user_name' => $userName,
                        'box_place_time'      => $now,
                    ]);

                // 并发抢占：跳过该位，不中断整批
                if (!$affected) {
                    $skipped[] = ['box_id' => $bid, 'reason' => '第 ' . (int) $slot['slot_no'] . ' 位已被占用，跳过'];
                    continue;
                }

                $placed[] = [
                    'slot_id'  => (int) $slot['id'],
                    'slot_no'  => (int) $slot['slot_no'],
                    'box_id'   => $bid,
                    'box_no'   => (string) $boxMap[$bid]['box_no'],
                    'box_name' => (string) $boxMap[$bid]['box_name'],
                    'color'    => $this->boxColor($bid),
                ];
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '放置失败：' . $e->getMessage()]);
        }

        // 还有盒子没放下的原因要说清楚：空位不够
        $unused = array_slice($candidates, $n);
        foreach ($unused as $bid) {
            $skipped[] = ['box_id' => $bid, 'reason' => '该层空位不足，未能放置'];
        }

        $msg = '成功放置 ' . count($placed) . ' 个档案盒';
        if (!empty($skipped)) {
            $msg .= '，' . count($skipped) . ' 个未放置';
        }

        return json([
            'code' => 200,
            'msg'  => $msg,
            'data' => [
                'cabinet_id' => $cabinetId,
                'layer_no'   => $layerNo,
                'placed'     => $placed,
                'skipped'    => $skipped,
            ],
        ]);
    }

    /**
     * 移除某个位上的档案盒（放回「未放置」池）
     *
     * POST /dms/archive_cabinet/remove_place { cabinet_id, layer_no, slot_no }
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function removePlace(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $cabinetId = (int) $request->param('cabinet_id', 0, 'intval');
        $layerNo   = (int) $request->param('layer_no', 0, 'intval');
        $slotNo    = (int) $request->param('slot_no', 0, 'intval');

        if ($cabinetId <= 0 || $layerNo <= 0 || $slotNo <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少柜/层/位信息']);
        }

        $slot = Db::name(self::SLOT_TABLE)
            ->where('cabinet_id', $cabinetId)
            ->where('layer_no', $layerNo)
            ->where('slot_no', $slotNo)
            ->find();
        if (!$slot) {
            return json(['code' => 404, 'msg' => '该位置不存在']);
        }
        if (empty($slot['box_id'])) {
            return json(['code' => 400, 'msg' => '该位置本来就是空的']);
        }

        Db::name(self::SLOT_TABLE)->where('id', (int) $slot['id'])->update([
            'box_id'              => null,
            'box_place_user_id'   => 0,
            'box_place_user_name' => '',
            'box_place_time'      => null,
        ]);

        return json(['code' => 200, 'msg' => '已移除']);
    }

    /**
     * 档案盒内的纸质档案明细
     *
     * GET /dms/archive_cabinet/box_docs?box_id=
     *
     * 放置页里「单击档案盒」时调用：展示这个盒子里装了哪些文件、各多少份。
     *
     * 盒内档案有两个来源，必须合并展示，否则会与「档案管理」列表的统计口径打架：
     *   1. 文件回收模块的归档记录（els_dms_doc_archive_log）—— 按「份」存储，
     *      这里按 draft_id 聚合成「文件」维度，给出份数与页码并集；
     *   2. 档案管理模块手工登记的纸质档案（els_dms_archive_file）—— 一条即为一份，
     *      盒内位置直接由 box_id 决定。
     * 因此放置页的盒子悬停提示与单击弹窗都会同时统计这两类数据。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function boxDocs(Request $request)
    {
        $boxId = (int) $request->param('box_id', 0, 'intval');
        if ($boxId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案盒ID']);
        }

        $box = Db::name(self::BOX_TABLE)->where('id', $boxId)->find();
        if (!$box) {
            return json(['code' => 404, 'msg' => '档案盒不存在']);
        }

        // 盒子位置（可能在别的柜子里，也可能还没放进柜子）
        $slot = Db::name(self::SLOT_TABLE)->where('box_id', $boxId)->find();
        $place = null;
        if ($slot) {
            $cabinetNo = (string) Db::name(self::CABINET_TABLE)
                ->where('id', (int) $slot['cabinet_id'])->value('cabinet_no');
            $place = [
                'cabinet_id' => (int) $slot['cabinet_id'],
                'cabinet_no' => $cabinetNo,
                'layer_no'   => (int) $slot['layer_no'],
                'slot_no'    => (int) $slot['slot_no'],
            ];
        }

        $logs = [];
        try {
            $logs = Db::name(self::ARCHIVE_LOG_TABLE)
                ->where('box_id', $boxId)
                ->order('id asc')
                ->field('id, draft_id, doc_code, doc_name, doc_version, barcode, page_no, copy_no, '
                    . 'archive_time, archive_user_name, archive_batch_no')
                ->select();
        } catch (\Exception $e) {
            // 归档表尚未建立时按「空盒」返回，页面照常可用
            $logs = [];
        }

        // 按文件聚合成「一个文件一条」，份数 = 该文件在本盒内的归档条数
        // 行结构：doc_code / doc_name / doc_version / copy_count / pages / barcodes /
        //         archive_time / archive_user_name / batch_no / source
        // 已出借（借阅中）的文件归档档案实物不在盒内，这里排除不展示。
        $borrowedSet = [];
        try {
            $borrowedSet = array_flip(\app\dms\service\ArchiveBorrowFlowService::borrowedDocDraftIds());
        } catch (\Exception $e) {
            $borrowedSet = [];
        }

        $docMap = [];
        foreach ($logs ?: [] as $r) {
            $did = (int) $r['draft_id'];
            if (isset($borrowedSet[$did])) {
                continue;
            }
            if (!isset($docMap[$did])) {
                $docMap[$did] = [
                    'draft_id'          => $did,
                    'doc_code'          => (string) $r['doc_code'],
                    'doc_name'          => (string) $r['doc_name'],
                    'doc_version'       => (string) $r['doc_version'],
                    'copy_count'        => 0,
                    'pages'             => [],
                    'barcodes'          => [],
                    'archive_time'      => (string) $r['archive_time'],
                    'archive_user_name' => (string) $r['archive_user_name'],
                    'batch_no'          => (string) $r['archive_batch_no'],
                    'source'            => 'doc',
                ];
            }
            $docMap[$did]['copy_count']++;
            if ((int) $r['page_no'] > 0) {
                $docMap[$did]['pages'][(int) $r['page_no']] = (int) $r['page_no'];
            }
            $docMap[$did]['barcodes'][] = (string) $r['barcode'];
            // 多次归档时，以最近一次的时间/操作人为准展示
            if ((string) $r['archive_time'] >= $docMap[$did]['archive_time']) {
                $docMap[$did]['archive_time']      = (string) $r['archive_time'];
                $docMap[$did]['archive_user_name'] = (string) $r['archive_user_name'];
            }
        }

        // ---------- 档案管理模块手工登记的纸质档案（同样装在本盒里） ----------
        // 这类档案一条即代表一份实物，没有页码明细，用「页数」充当页码说明。
        foreach ($this->manualBoxFiles($boxId) as $f) {
            $key = 'm' . (int) $f['id'];
            $pageCount = (int) $f['page_count'];
            $docMap[$key] = [
                'draft_id'          => 0,
                'manual_id'         => (int) $f['id'],
                'doc_code'          => (string) $f['archive_no'],
                'doc_name'          => (string) $f['archive_name'],
                'doc_version'       => '',
                'copy_count'        => 1,
                'pages'             => $pageCount > 0 ? [$pageCount] : [],
                'barcodes'          => [],
                'archive_time'      => (string) $f['create_time'],
                'archive_user_name' => (string) $f['create_user_name'],
                'batch_no'          => '',
                'source'            => 'manual',
                'destroyed'         => (string) $f['status'] === 'destroyed' ? 1 : 0,
            ];
        }

        $docList = [];
        $totalCopies = 0;
        foreach ($docMap as $d) {
            $pages = array_values($d['pages']);
            sort($pages);
            $totalCopies += $d['copy_count'];
            $isManual = ($d['source'] === 'manual');
            $docList[] = [
                'draft_id'          => $d['draft_id'],
                'manual_id'         => isset($d['manual_id']) ? $d['manual_id'] : 0,
                'source'            => $d['source'],
                'source_text'       => $isManual ? '纸质档案' : '文件归档',
                'doc_code'          => $d['doc_code'],
                'doc_name'          => $d['doc_name'],
                'doc_version'       => $d['doc_version'],
                'copy_count'        => $d['copy_count'],
                'pages'             => $pages,
                // 手工登记档案记录的是「页数」而不是具体页码，展示时前面加「共」
                'page_text'         => empty($pages) ? ''
                    : ($isManual ? '共 ' . $pages[0] . ' 页' : implode('、', $pages)),
                'barcodes'          => $d['barcodes'],
                'archive_time'      => $d['archive_time'],
                'archive_user_name' => $d['archive_user_name'],
                'batch_no'          => $d['batch_no'],
                'destroyed'         => isset($d['destroyed']) ? $d['destroyed'] : 0,
            ];
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'box' => [
                    'id'       => (int) $box['id'],
                    'box_no'   => (string) $box['box_no'],
                    'box_name' => (string) $box['box_name'],
                    'color'    => $this->boxColor($boxId),
                    'remark'   => (string) $box['remark'],
                ],
                'place'       => $place,
                'doc_count'   => count($docList),
                'copy_count'  => $totalCopies,
                'docs'        => $docList,
            ],
        ]);
    }

    /**
     * 批量统计档案盒已归档的纸质档案
     *
     * 口径与 boxDocs 保持一致：文件回收归档记录（按份计）+ 档案管理手工登记的
     * 纸质档案（一条即一份），否则悬停提示与弹窗里的数字会互相对不上。
     *
     * @param array $boxIds
     * @return array box_id => ['doc_count' => int, 'copy_count' => int]
     */
    private function boxArchiveStat(array $boxIds)
    {
        if (empty($boxIds)) {
            return [];
        }

        $stat = [];
        foreach ($boxIds as $bid) {
            $stat[(int) $bid] = ['doc_count' => 0, 'copy_count' => 0];
        }

        $docMap = [];

        // ---------- 来源一：文件回收模块的归档记录（按份） ----------
        try {
            $rows = Db::name(self::ARCHIVE_LOG_TABLE)
                ->whereIn('box_id', $boxIds)
                ->field('box_id, draft_id')
                ->select();
        } catch (\Exception $e) {
            // 归档表尚未建立：按 0 处理，不影响放置页其它功能
            $rows = [];
        }

        // 已出借（借阅中）的文件归档档案实物不在盒内，不计入统计
        $borrowedSet = [];
        try {
            $borrowedSet = array_flip(\app\dms\service\ArchiveBorrowFlowService::borrowedDocDraftIds());
        } catch (\Exception $e) {
            $borrowedSet = [];
        }

        foreach ($rows ?: [] as $r) {
            $bid = (int) $r['box_id'];
            if (!isset($stat[$bid])) {
                continue;
            }
            if (isset($borrowedSet[(int) $r['draft_id']])) {
                continue;
            }
            $stat[$bid]['copy_count']++;
            $docMap[$bid]['d' . (int) $r['draft_id']] = true;
        }

        // ---------- 来源二：档案管理模块手工登记的纸质档案（一盒一条） ----------
        try {
            $files = Db::name(self::ARCHIVE_FILE_TABLE)
                ->whereIn('box_id', $boxIds)
                ->where('status', 'in_stock')
                ->field('id, box_id')
                ->select();
        } catch (\Exception $e) {
            $files = [];
        }

        foreach ($files ?: [] as $f) {
            $bid = (int) $f['box_id'];
            if (!isset($stat[$bid])) {
                continue;
            }
            $stat[$bid]['copy_count']++;
            $docMap[$bid]['m' . (int) $f['id']] = true;
        }

        foreach ($docMap as $bid => $docs) {
            $stat[(int) $bid]['doc_count'] = count($docs);
        }

        return $stat;
    }

    /**
     * 某档案盒内手工登记的纸质档案
     *
     * 已销毁、已出借的不计入：销毁属于台账留痕、出借期间实物不在盒内，
     * 继续显示会造成「盒里还有东西」的误解（需求：已出借档案在档案柜放置页不可见）。
     *
     * @param int $boxId
     * @return array
     */
    private function manualBoxFiles($boxId)
    {
        try {
            return Db::name(self::ARCHIVE_FILE_TABLE)
                ->where('box_id', (int) $boxId)
                ->where('status', 'in_stock')
                ->order('id asc')
                ->field('id, archive_no, archive_name, page_count, status, create_user_name, create_time')
                ->select();
        } catch (\Exception $e) {
            // 表尚未建立时按「无手工档案」处理，页面照常可用
            return [];
        }
    }

    /**
     * 批量取出档案盒编号，供列表/详情复用
     *
     * @param array $slots 格记录集合
     * @return array box_id => ['box_no' => ..., 'box_name' => ..., 'color' => ...]
     */
    private function loadBoxMap($slots)
    {
        $ids = [];
        foreach ($slots ?: [] as $s) {
            $bid = isset($s['box_id']) ? (int) $s['box_id'] : 0;
            if ($bid > 0) {
                $ids[$bid] = $bid;
            }
        }
        if (empty($ids)) {
            return [];
        }

        $rows = Db::name(self::BOX_TABLE)
            ->whereIn('id', array_values($ids))
            ->field('id, box_no, box_name')
            ->select();

        $map = [];
        foreach ($rows ?: [] as $r) {
            $bid = (int) $r['id'];
            $map[$bid] = [
                'box_no'   => (string) $r['box_no'],
                'box_name' => (string) $r['box_name'],
                'color'    => $this->boxColor($bid),
            ];
        }
        return $map;
    }

    /**
     * 档案盒封面配色
     *
     * 真实档案盒按年度/部门用不同颜色区分，3D 场景里也沿用这套习惯：
     * 同一编号的盒子在任何柜子、任何时间渲染出的颜色都一致（前端重排刷新不会跳色）。
     *
     * @param int $boxId
     * @return string 十六进制颜色
     */
    private function boxColor($boxId)
    {
        $palette = [
            '#8B2E2E', // 档案红
            '#2F5D8C', // 藏青
            '#4A6B3A', // 墨绿
            '#8A6A34', // 牛皮纸棕
            '#5A4A6E', // 灰紫
            '#7A5230', // 深棕
            '#3D6B6B', // 深青
        ];
        $idx = abs((int) $boxId) % count($palette);
        return $palette[$idx];
    }

    /**
     * 生成位的展示标签（如 A-01-3-5：柜号-层-位）
     *
     * 这里只按「层号-位号」组装，柜号由前端拼接，避免后端拼字符串时和前端口径不一致。
     *
     * @param int $cabinetId
     * @param int $layerCount
     * @param int $slotPerLayer
     * @return array "layer-slot" => label
     */
    private function buildLabels($cabinetId, $layerCount, $slotPerLayer)
    {
        $labels = [];
        for ($layerNo = 1; $layerNo <= $layerCount; $layerNo++) {
            for ($slotNo = 1; $slotNo <= $slotPerLayer; $slotNo++) {
                $labels[$layerNo . '-' . $slotNo] = $layerNo . '-' . $slotNo;
            }
        }
        return $labels;
    }

    /**
     * 解析前端传来的 ID 列表（兼容数组与逗号串），去重后返回正整数数组
     *
     * @param mixed $input
     * @return array
     */
    private function parseIdList($input)
    {
        $out = [];
        if (is_array($input)) {
            foreach ($input as $v) {
                $n = (int) $v;
                if ($n > 0) {
                    $out[$n] = $n;
                }
            }
        } elseif (is_string($input) && trim($input) !== '') {
            foreach (explode(',', $input) as $v) {
                $n = (int) trim($v);
                if ($n > 0) {
                    $out[$n] = $n;
                }
            }
        }
        return array_values($out);
    }

    /**
     * 新增档案柜
     *
     * 保存后按「层数 × 每层位数」自动展开生成层与格记录。
     *
     * POST /dms/archive_cabinet/save { cabinet_no, layer_count, slot_per_layer, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function save(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $cabinetNo    = trim((string) $request->param('cabinet_no', ''));
        $layerCount   = (int) $request->param('layer_count', 0, 'intval');
        $slotPerLayer = (int) $request->param('slot_per_layer', 0, 'intval');
        $remark       = trim((string) $request->param('remark', ''));

        // ---------- 基础校验 ----------
        if ($cabinetNo === '') {
            return json(['code' => 400, 'msg' => '请输入档案柜编号']);
        }
        if (mb_strlen($cabinetNo, 'UTF-8') > 50) {
            return json(['code' => 400, 'msg' => '档案柜编号不能超过 50 个字符']);
        }
        if ($layerCount <= 0) {
            return json(['code' => 400, 'msg' => '层数必须为正整数']);
        }
        if ($layerCount > self::MAX_LAYER) {
            return json(['code' => 400, 'msg' => '层数不能超过 ' . self::MAX_LAYER]);
        }
        if ($slotPerLayer <= 0) {
            return json(['code' => 400, 'msg' => '每层位数必须为正整数']);
        }
        if ($slotPerLayer > self::MAX_SLOT) {
            return json(['code' => 400, 'msg' => '每层位数不能超过 ' . self::MAX_SLOT]);
        }

        // ---------- 编号唯一性 ----------
        if ($this->cabinetNoExists($cabinetNo, 0)) {
            return json(['code' => 400, 'msg' => '档案柜编号「' . $cabinetNo . '」已存在，请更换']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        Db::startTrans();
        try {
            $cabinetId = Db::name(self::CABINET_TABLE)->insertGetId([
                'cabinet_no'       => $cabinetNo,
                'layer_count'      => $layerCount,
                'slot_per_layer'   => $slotPerLayer,
                'remark'           => $remark,
                'create_user_id'   => $userId,
                'create_user_name' => (string) $userName,
                'create_time'      => $now,
                'update_time'      => $now,
            ]);

            $this->buildLayersAndSlots($cabinetId, $layerCount, $slotPerLayer, $now);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();

            // 并发下两个请求同时通过唯一性检查时，由数据库唯一键兜底
            if ($this->cabinetNoExists($cabinetNo, 0)) {
                return json(['code' => 400, 'msg' => '档案柜编号「' . $cabinetNo . '」已存在，请更换']);
            }
            return json(['code' => 500, 'msg' => '保存失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '保存成功',
            'data' => [
                'id'             => (int) $cabinetId,
                'cabinet_no'     => $cabinetNo,
                'layer_count'    => $layerCount,
                'slot_per_layer' => $slotPerLayer,
                'capacity'       => $layerCount * $slotPerLayer,
            ],
        ]);
    }

    /**
     * 删除档案柜（连同其层与格一并删除）
     *
     * POST /dms/archive_cabinet/delete { id }
     * @param Request $request
     * @return \think\response\Json
     */
    public function delete(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $id = (int) $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少档案柜ID']);
        }

        $cabinet = Db::name(self::CABINET_TABLE)->where('id', $id)->find();
        if (!$cabinet) {
            return json(['code' => 404, 'msg' => '档案柜不存在']);
        }

        Db::startTrans();
        try {
            Db::name(self::SLOT_TABLE)->where('cabinet_id', $id)->delete();
            Db::name(self::LAYER_TABLE)->where('cabinet_id', $id)->delete();
            Db::name(self::CABINET_TABLE)->where('id', $id)->delete();
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '删除失败：' . $e->getMessage()]);
        }

        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 档案柜编号是否已存在
     *
     * @param string $cabinetNo
     * @param int    $excludeId 排除的档案柜ID（编辑自身时用）
     * @return bool
     */
    private function cabinetNoExists($cabinetNo, $excludeId = 0)
    {
        $query = Db::name(self::CABINET_TABLE)->where('cabinet_no', $cabinetNo);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return (bool) $query->count();
    }

    /**
     * 按层数与每层位数展开生成层记录与格记录
     *
     * @param int    $cabinetId
     * @param int    $layerCount
     * @param int    $slotPerLayer
     * @param string $now
     * @return void
     */
    private function buildLayersAndSlots($cabinetId, $layerCount, $slotPerLayer, $now)
    {
        $cabinetId    = (int) $cabinetId;
        $layerCount   = (int) $layerCount;
        $slotPerLayer = (int) $slotPerLayer;

        for ($layerNo = 1; $layerNo <= $layerCount; $layerNo++) {
            $layerId = Db::name(self::LAYER_TABLE)->insertGetId([
                'cabinet_id'  => $cabinetId,
                'layer_no'    => $layerNo,
                'slot_count'  => $slotPerLayer,
                'create_time' => $now,
            ]);

            $slotRows = [];
            for ($slotNo = 1; $slotNo <= $slotPerLayer; $slotNo++) {
                $slotRows[] = [
                    'cabinet_id'  => $cabinetId,
                    'layer_id'    => $layerId,
                    'layer_no'    => $layerNo,
                    'slot_no'     => $slotNo,
                    'create_time' => $now,
                ];
            }

            // 分批写入，避免单条 SQL 过大
            foreach (array_chunk($slotRows, 200) as $chunk) {
                Db::name(self::SLOT_TABLE)->insertAll($chunk);
            }
        }
    }
}
