<?php
namespace app\dms\controller;

use think\Request;
use think\Db;

/**
 * 档案管理 —— 档案盒
 *
 * 业务口径：
 *   · 档案盒编号全局唯一，是封面卡片 / 盒脊贴上二维码的编码依据；
 *   · 可绑定多个文档分类（多对多），用于界定该档案盒收纳哪些类型的档案；
 *   · 档案有效期为日期，非必填。
 *
 * Class ArchiveBox
 * @package app\dms\controller
 */
class ArchiveBox extends Base
{
    /** 档案盒表（不含前缀） */
    const BOX_TABLE = 'dms_archive_box';

    /** 档案盒 ↔ 分类关联表 */
    const BOX_CATEGORY_TABLE = 'dms_archive_box_category';

    /** 文档分类表 */
    const CATEGORY_TABLE = 'dms_doc_category';

    /**
     * 档案盒管理页面
     */
    public function index()
    {
        return $this->fetch('archive_box/index');
    }

    /**
     * 档案盒列表
     *
     * 列表字段：档案盒编号、文档类型、档案盒名称、档案有效期、操作
     *
     * GET /dms/archive_box/getList?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = Db::name(self::BOX_TABLE);
        if ($keyword !== '') {
            $query->where('box_no|box_name|remark', 'like', '%' . $keyword . '%');
        }

        $rows = $query->order('id desc')->select();

        // 一次性取出全部关联，避免逐行查询
        $boxIds = [];
        foreach ($rows ?: [] as $r) {
            $boxIds[] = (int) $r['id'];
        }

        $relMap = [];   // box_id => [category_id, ...]
        if (!empty($boxIds)) {
            $rels = Db::name(self::BOX_CATEGORY_TABLE)
                ->whereIn('box_id', $boxIds)
                ->field('box_id, category_id')
                ->select();
            foreach ($rels ?: [] as $rel) {
                $relMap[(int) $rel['box_id']][] = (int) $rel['category_id'];
            }
        }

        // 分类名称
        $catIds = [];
        foreach ($relMap as $ids) {
            foreach ($ids as $cid) {
                $catIds[$cid] = true;
            }
        }
        $catNameMap = [];
        if (!empty($catIds)) {
            $cats = Db::name(self::CATEGORY_TABLE)
                ->whereIn('id', array_keys($catIds))
                ->whereNull('delete_time')
                ->field('id, category_name')
                ->select();
            foreach ($cats ?: [] as $c) {
                $catNameMap[(int) $c['id']] = (string) $c['category_name'];
            }
        }

        $list = [];
        $today = date('Y-m-d');
        foreach ($rows ?: [] as $r) {
            $boxId = (int) $r['id'];
            $ids = isset($relMap[$boxId]) ? $relMap[$boxId] : [];

            $names = [];
            foreach ($ids as $cid) {
                if (isset($catNameMap[$cid])) {
                    $names[] = $catNameMap[$cid];
                }
            }

            $expire = !empty($r['expire_date']) ? (string) $r['expire_date'] : '';

            $list[] = [
                'id'              => $boxId,
                'box_no'          => (string) $r['box_no'],
                'box_name'        => (string) $r['box_name'],
                'category_ids'    => $ids,
                'category_names'  => $names,
                // 文档类型展示串：绑定多个分类时用「、」连接
                'category_text'   => empty($names) ? '' : implode('、', $names),
                'expire_date'     => $expire,
                'is_expired'      => ($expire !== '' && $expire < $today) ? 1 : 0,
                'remark'          => (string) $r['remark'],
                'create_user_name'=> (string) $r['create_user_name'],
                'create_time'     => (string) $r['create_time'],
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 新增档案盒
     *
     * POST /dms/archive_box/save
     *      { box_no, box_name, category_ids[]|category_ids(逗号串), expire_date, remark }
     * @param Request $request
     * @return \think\response\Json
     */
    public function save(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $boxNo     = trim((string) $request->param('box_no', ''));
        $boxName   = trim((string) $request->param('box_name', ''));
        $expireRaw = trim((string) $request->param('expire_date', ''));
        $remark    = trim((string) $request->param('remark', ''));
        $catInput  = $request->param('category_ids', []);

        // ---------- 基础校验 ----------
        if ($boxNo === '') {
            return json(['code' => 400, 'msg' => '请输入档案盒编号']);
        }
        if (mb_strlen($boxNo, 'UTF-8') > 50) {
            return json(['code' => 400, 'msg' => '档案盒编号不能超过 50 个字符']);
        }
        if ($boxName === '') {
            return json(['code' => 400, 'msg' => '请输入档案盒名称']);
        }
        if (mb_strlen($boxName, 'UTF-8') > 200) {
            return json(['code' => 400, 'msg' => '档案盒名称不能超过 200 个字符']);
        }

        // 有效期：非必填，填了必须是合法日期
        $expireDate = null;
        if ($expireRaw !== '') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expireRaw)) {
                return json(['code' => 400, 'msg' => '档案有效期格式应为 YYYY-MM-DD']);
            }
            list($y, $m, $d) = array_map('intval', explode('-', $expireRaw));
            if (!checkdate($m, $d, $y)) {
                return json(['code' => 400, 'msg' => '档案有效期不是合法日期']);
            }
            $expireDate = $expireRaw;
        }

        // ---------- 分类解析（多选，非必填） ----------
        $categoryIds = $this->parseCategoryIds($catInput);

        // ---------- 编号唯一性 ----------
        if ($this->boxNoExists($boxNo, 0)) {
            return json(['code' => 400, 'msg' => '档案盒编号「' . $boxNo . '」已存在，请更换']);
        }

        $now      = date('Y-m-d H:i:s');
        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();

        Db::startTrans();
        try {
            $boxId = Db::name(self::BOX_TABLE)->insertGetId([
                'box_no'           => $boxNo,
                'box_name'         => $boxName,
                'expire_date'      => $expireDate,
                'remark'           => $remark,
                'create_user_id'   => $userId,
                'create_user_name' => (string) $userName,
                'create_time'      => $now,
                'update_time'      => $now,
            ]);

            $this->saveCategories($boxId, $categoryIds, $now);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            if ($this->boxNoExists($boxNo, 0)) {
                return json(['code' => 400, 'msg' => '档案盒编号「' . $boxNo . '」已存在，请更换']);
            }
            return json(['code' => 500, 'msg' => '保存失败：' . $e->getMessage()]);
        }

        return json([
            'code' => 200,
            'msg'  => '保存成功',
            'data' => [
                'id'            => (int) $boxId,
                'box_no'        => $boxNo,
                'box_name'      => $boxName,
                'category_ids'  => $categoryIds,
                'expire_date'   => $expireDate ?: '',
            ],
        ]);
    }

    /**
     * 删除档案盒（连同分类关联）
     *
     * POST /dms/archive_box/delete { id }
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
            return json(['code' => 400, 'msg' => '参数错误：缺少档案盒ID']);
        }

        if (!Db::name(self::BOX_TABLE)->where('id', $id)->find()) {
            return json(['code' => 404, 'msg' => '档案盒不存在']);
        }

        Db::startTrans();
        try {
            Db::name(self::BOX_CATEGORY_TABLE)->where('box_id', $id)->delete();
            Db::name(self::BOX_TABLE)->where('id', $id)->delete();
            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '删除失败：' . $e->getMessage()]);
        }

        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 文档分类搜索（供「是否绑定分类」下拉使用）
     *
     * 数据源即 /dms/doc_category/index 的分类树，这里返回扁平化后的可选列表，
     * 附带层级用于下拉缩进展示，便于区分同名不同分支的分类。
     *
     * GET /dms/archive_box/categories?keyword=
     * @param Request $request
     * @return \think\response\Json
     */
    public function categories(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        $query = Db::name(self::CATEGORY_TABLE)
            ->whereNull('delete_time')
            ->where('status', 1);

        if ($keyword !== '') {
            $query->where('category_name|category_code', 'like', '%' . $keyword . '%');
        }

        $rows = $query->order('category_path asc, sort_order asc')
            ->field('id, parent_id, category_name, category_code, category_level, category_path')
            ->select();

        $list = [];
        foreach ($rows ?: [] as $r) {
            $list[] = [
                'id'             => (int) $r['id'],
                'parent_id'      => (int) $r['parent_id'],
                'category_name'  => (string) $r['category_name'],
                'category_code'  => (string) $r['category_code'],
                'category_level' => (int) $r['category_level'],
                // 下拉展示用：按层级缩进
                'display_name'   => str_repeat('　', max(0, (int)$r['category_level'] - 1)) . $r['category_name'],
            ];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list]);
    }

    /**
     * 解析前端传来的分类ID（兼容数组与逗号串），并过滤掉不存在的分类
     *
     * @param mixed $input
     * @return array
     */
    private function parseCategoryIds($input)
    {
        $ids = [];
        if (is_array($input)) {
            foreach ($input as $v) {
                $n = (int) $v;
                if ($n > 0) {
                    $ids[$n] = $n;
                }
            }
        } elseif (is_string($input) && trim($input) !== '') {
            foreach (explode(',', $input) as $v) {
                $n = (int) trim($v);
                if ($n > 0) {
                    $ids[$n] = $n;
                }
            }
        }

        if (empty($ids)) {
            return [];
        }

        // 只保留真实存在的分类，避免脏 ID 写入关联表
        $valid = Db::name(self::CATEGORY_TABLE)
            ->whereIn('id', array_keys($ids))
            ->whereNull('delete_time')
            ->column('id');

        $out = [];
        foreach ($valid ?: [] as $v) {
            $out[] = (int) $v;
        }
        return $out;
    }

    /**
     * 写入档案盒与分类的关联
     *
     * @param int    $boxId
     * @param array  $categoryIds
     * @param string $now
     * @return void
     */
    private function saveCategories($boxId, array $categoryIds, $now)
    {
        if (empty($categoryIds)) {
            return;
        }

        // 去重：重复的 category_id 会撞上 uk_box_category 唯一键，
        // 导致整个保存事务回滚（表现为「选了分类就创建失败」）。
        $categoryIds = array_values(array_unique(array_map('intval', $categoryIds)));

        $rows = [];
        foreach ($categoryIds as $cid) {
            if ($cid <= 0) {
                continue;
            }
            $rows[] = [
                'box_id'      => (int) $boxId,
                'category_id' => $cid,
                'create_time' => $now,
            ];
        }

        if (empty($rows)) {
            return;
        }
        Db::name(self::BOX_CATEGORY_TABLE)->insertAll($rows);
    }

    /**
     * 档案盒编号是否已存在
     *
     * @param string $boxNo
     * @param int    $excludeId
     * @return bool
     */
    private function boxNoExists($boxNo, $excludeId = 0)
    {
        $query = Db::name(self::BOX_TABLE)->where('box_no', $boxNo);
        if ($excludeId > 0) {
            $query->where('id', '<>', $excludeId);
        }
        return (bool) $query->count();
    }
}
