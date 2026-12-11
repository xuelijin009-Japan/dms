<?php
namespace app\dms\controller;

use think\Request;
use think\Db;

/**
 * 文件分发控制器
 * Class DocDistribution
 * @package app\dms\controller
 */
class DocDistribution extends Base
{
    /**
     * 文件待分发列表页
     */
    public function index()
    {
        return $this->fetch('doc_distribution/index');
    }

    /**
     * 获取文件待分发列表
     * 数据：已生效文档，且在「纸质文档发放部门」区域选择了对应的部门和份数
     * GET /dms/doc_distribution/getList?keyword=xxx
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');

        // 查询已生效、且配置了纸质文档发放部门（paper_dept_list 非空）的文档
        $query = Db::name('dms_doc_draft')
            ->where('status', 'effective')
            ->whereNull('delete_time')
            ->whereNotNull('paper_dept_list')
            ->where('paper_dept_list', '<>', '');

        if ($keyword) {
            $query->where('doc_code|doc_name|doc_version', 'like', '%' . $keyword . '%');
        }

        $drafts = $query->order('id desc')
            ->field('id, doc_code, doc_name, doc_version, category_name, paper_dept_list')
            ->select();

        // 收集涉及的部门ID，批量查询部门名称
        $deptIds = [];
        foreach ($drafts as $d) {
            $list = json_decode($d['paper_dept_list'], true);
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (!empty($item['dept_id'])) {
                        $deptIds[] = intval($item['dept_id']);
                    }
                }
            }
        }

        $deptMap = [];
        if (!empty($deptIds)) {
            $deptMap = Db::name('department')
                ->where('status', 1)
                ->whereIn('id', array_unique($deptIds))
                ->column('department_name', 'id');
        }

        // 展开为「文档 × 分发部门」行
        $rows = [];
        foreach ($drafts as $d) {
            $list = json_decode($d['paper_dept_list'], true);
            if (!is_array($list) || empty($list)) {
                continue;
            }
            foreach ($list as $item) {
                if (empty($item['dept_id'])) {
                    continue;
                }
                $copies = isset($item['copies']) ? intval($item['copies']) : 0;
                if ($copies <= 0) {
                    continue;
                }
                $deptId = intval($item['dept_id']);
                $rows[] = [
                    'draft_id'      => $d['id'],
                    'doc_code'      => $d['doc_code'] ?: '',
                    'doc_name'      => $d['doc_name'] ?: '',
                    'doc_version'   => $d['doc_version'] ?: '',
                    'category_name' => $d['category_name'] ?: '',
                    'dept_id'       => $deptId,
                    'dept_name'     => isset($deptMap[$deptId]) ? $deptMap[$deptId] : ('部门#' . $deptId),
                    'plan_copies'   => $copies,   // 拟发份数
                    'sent_copies'   => 0,          // 已发份数：默认0，后续扫码接收统计
                ];
            }
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => $rows,
        ]);
    }
}
