<?php
namespace app\dms\controller;

use think\Request;
use think\Db;
use app\dms\service\DocReviewService;
use app\dms\service\DmsSignService;
use app\dms\model\GxpDocumentModel;

/**
 * 文档定期复审管理控制器
 *
 * 展示「到期待复审」的文档列表，并提供完整复审闭环：
 *   1) 复审过程中可像起草文档一样查看文档详细内容（正文 / 附件 / 审批记录）；
 *   2) 提交复审结论（继续有效 / 需要修订 / 建议作废）+ 电子签名（与起草审批同口径）；
 *   3) 复审完成后重置复核周期（last_review_date = 当天），文档回到 GxP 列表重新计时。
 *
 * Class DocReview
 * @package app\dms\controller
 */
class DocReview extends Base
{
    /**
     * 复审管理列表页
     */
    public function index()
    {
        return $this->fetch('doc_review/index');
    }

    /**
     * 复审详情页（复审工作台：查看文档内容 + 提交复审结论）
     */
    public function detail()
    {
        $id = input('id', 0, 'intval');
        if ($id <= 0) {
            $this->error('参数错误');
        }
        return $this->fetch('doc_review/detail', ['doc_id' => $id]);
    }

    /**
     * 待复审文档列表（分页 + 关键词）
     *
     * GET /dms/doc_review/getList?keyword=&page=&limit=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getList(Request $request)
    {
        $page    = $request->param('page', 1, 'intval');
        $limit   = $request->param('limit', 15, 'intval');
        $keyword = $request->param('keyword', '', 'trim');

        $result = DocReviewService::getPendingList($keyword, $page, $limit);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => $result,
        ]);
    }

    /**
     * 复审详情（复用 GxP 文档详情，附加复审信息）
     *
     * GET /dms/doc_review/getDetail?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getDetail(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        $model  = new GxpDocumentModel();
        $detail = $model->getEffectiveDetail($id);
        if (!$detail) {
            return json(['code' => 404, 'msg' => '文档不存在或尚未生效']);
        }

        // 附加复审信息：复核周期 / 复核基准 / 应复审日期
        $categoryId = isset($detail['category_id']) ? (int) $detail['category_id'] : 0;
        $rule  = DocReviewService::reviewRuleByCategory($categoryId);
        $cycle = $rule ? (int) $rule['review_cycle'] : 0;

        $baseDate = (!empty($detail['last_review_date']))
            ? (string) $detail['last_review_date']
            : (string) $detail['expected_effect_date'];

        $detail['review_cycle']     = $cycle;
        $detail['last_review_date'] = isset($detail['last_review_date']) ? (string) $detail['last_review_date'] : '';
        $detail['due_date']         = DocReviewService::calcDueDate($baseDate, $cycle);

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => $detail,
        ]);
    }

    /**
     * 当前登录用户的电子签名信息（与起草审批同一签名模式）
     *
     * GET /dms/doc_review/getSignInfo
     * @return \think\response\Json
     */
    public function getSignInfo()
    {
        $userId = $this->getUserId();
        if ($userId <= 0) {
            return json(['code' => 401, 'msg' => '未登录']);
        }

        $user = Db::name('tms_user')->where('id', $userId)->find();
        if (!$user) {
            return json(['code' => 404, 'msg' => '用户不存在']);
        }

        $position = '';
        try {
            $rows = Db::query(
                "SELECT p.position_name FROM els_tms_user_position up
                 LEFT JOIN els_tms_position p ON up.position_id = p.id
                 WHERE up.user_id = ? LIMIT 1",
                [$userId]
            );
            if (!empty($rows) && !empty($rows[0]['position_name'])) {
                $position = $rows[0]['position_name'];
            }
        } catch (\Exception $e) {
            $position = '';
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'user_id'   => (int) $user['id'],
                'username'  => $user['username'],
                'real_name' => $user['real_name'],
                'position'  => $position,
            ],
        ]);
    }

    /**
     * 历史复审记录
     *
     * GET /dms/doc_review/getReviewLogs?id=
     * @param Request $request
     * @return \think\response\Json
     */
    public function getReviewLogs(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => DocReviewService::reviewLogs($id),
        ]);
    }

    /**
     * 提交复审结论（结论记录 + 电子签名 + 重置复核周期）
     *
     * POST /dms/doc_review/submit { draft_id, conclusion, opinion, sign_password, sign_meaning }
     *
     * 合规顺序：先完成电子签名（§11.200 密码重认证），再写复审记录与重置基准，
     * 避免密码错误时却已产生「未签名的复审结论」这种合规脏数据。
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function submit(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $draftId      = (int) $request->post('draft_id', 0, 'intval');
        $conclusion   = trim((string) $request->post('conclusion', ''));
        $opinion      = trim((string) $request->post('opinion', ''));
        $signPassword = (string) $request->post('sign_password', '');
        $signMeaning  = trim((string) $request->post('sign_meaning', ''));

        if ($draftId <= 0) {
            return json(['code' => 400, 'msg' => '参数错误：缺少文档ID']);
        }
        if (!in_array($conclusion, ['continue', 'revise', 'void'], true)) {
            return json(['code' => 400, 'msg' => '复审结论不合法']);
        }
        if ($signPassword === '') {
            return json([
                'code'      => 400,
                'msg'       => '复审需完成电子签名，请输入签名密码（21 CFR Part 11 §11.200）',
                'need_sign' => true,
            ]);
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', $draftId)
            ->whereNull('delete_time')
            ->find();
        if (!$draft) {
            return json(['code' => 404, 'msg' => '文档不存在或已删除']);
        }
        if ($draft['status'] !== 'effective') {
            return json(['code' => 400, 'msg' => '只有已生效的文档才能复审']);
        }

        // 仅对待复审文档执行复审（防止越权提交或重复提交：复审后复核基准已重置，不再待复审）
        $dueIds = DocReviewService::dueReviewDocIds();
        if (!in_array($draftId, $dueIds, true)) {
            return json(['code' => 400, 'msg' => '该文档当前不在待复审状态，可能已复审或尚未到期']);
        }

        // 重置后的下次应复审日期 = 今天 + 复核周期
        $categoryId = isset($draft['category_id']) ? (int) $draft['category_id'] : 0;
        $rule  = DocReviewService::reviewRuleByCategory($categoryId);
        $cycle = $rule ? (int) $rule['review_cycle'] : 0;
        $today = date('Y-m-d');
        $nextReviewDate = DocReviewService::calcDueDate($today, $cycle);

        // ==================== 电子签名（先验签，再动业务状态） ====================
        $signResult = DmsSignService::signReview([
            'draft_id'         => $draftId,
            'conclusion'       => $conclusion,
            'opinion'          => $opinion,
            'password'         => $signPassword,
            'meaning'          => $signMeaning,
            'next_review_date' => $nextReviewDate,
        ]);
        if (!is_array($signResult) || (int) $signResult['code'] !== 200) {
            return json([
                'code'      => isset($signResult['code']) ? $signResult['code'] : 400,
                'msg'       => isset($signResult['msg']) ? $signResult['msg'] : '电子签名失败，复审未执行',
                'need_sign' => true,
            ]);
        }
        $signature = $signResult['data'];

        $userId   = (int) $this->getUserId();
        $userName = $this->getRealname() ?: $this->getUsername();
        $now      = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            // 写复审记录
            Db::name('dms_doc_review_log')->insert([
                'draft_id'         => $draftId,
                'doc_code'         => (string) $draft['doc_code'],
                'doc_name'         => (string) $draft['doc_name'],
                'doc_version'      => (string) $draft['doc_version'],
                'category_id'      => $categoryId,
                'category_name'    => isset($draft['category_name']) ? (string) $draft['category_name'] : '',
                'conclusion'       => $conclusion,
                'opinion'          => $opinion,
                'reviewer_id'      => $userId,
                'reviewer_name'    => (string) $userName,
                'reviewer_title'   => (string) $signature['signer_title'],
                'signature_id'     => (int) $signature['signature_id'],
                'signature_no'     => (string) $signature['signature_no'],
                'sign_time'        => (string) $signature['sign_time'],
                'review_time'      => $now,
                'next_review_date' => $nextReviewDate,
                'create_time'      => $now,
            ]);

            // 重置复核周期：复核基准 = 当天（下次到期 = 当天 + 复核周期）
            Db::name('dms_doc_draft')->where('id', $draftId)->update([
                'last_review_date' => $today,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            return json(['code' => 500, 'msg' => '复审提交失败：' . $e->getMessage()]);
        }

        $conclusionText = isset(DocReviewService::$conclusionText[$conclusion])
            ? DocReviewService::$conclusionText[$conclusion]
            : $conclusion;

        return json([
            'code' => 200,
            'msg'  => '复审完成，结论：' . $conclusionText,
            'data' => [
                'draft_id'         => $draftId,
                'conclusion'       => $conclusion,
                'conclusion_text'  => $conclusionText,
                'next_review_date' => $nextReviewDate,
                'signature_no'     => (string) $signature['signature_no'],
                'signer_name'      => (string) $signature['signer_name'],
                'sign_time'        => (string) $signature['sign_time'],
            ],
        ]);
    }
}
