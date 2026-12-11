<?php
namespace app\dms\controller;

use think\Controller;
use think\Request;
use app\dms\service\DocShareFlowService;

/**
 * GxP 文档外部分享访问控制器（公开页面，免登录）
 *
 * 【为什么不继承 Base】
 *   Base 会强制校验 dms/qrs 登录态，而分享链接是给外部人员（无系统账号）用的，
 *   因此这里继承 think\Controller，自行做校验，绝不能复用登录态相关的逻辑。
 *
 * 【安全边界】
 *   · token 为 32 位随机串，不可枚举；
 *   · 提取密码只在服务端比对，任何接口都不回传；
 *   · 校验通过后链接立即置为 used（条件更新，防并发重放），并删除七牛云对象；
 *   · 所有接口只暴露必要字段，不返回内部文件路径。
 *
 * Class DocSharePublic
 * @package app\dms\controller
 */
class DocSharePublic extends Controller
{
    /**
     * 分享页（输入提取密码）
     * GET /dms/doc_share/view?t=&lt;token&gt;
     *
     * @return mixed
     */
    public function view()
    {
        $token = trim((string) input('t', '', 'trim'));

        if ($token === '') {
            return $this->renderState('⚠️', '链接不正确', '缺少分享标识，请向分享人索取完整链接。');
        }

        $info = DocShareFlowService::infoByToken($token);
        if (!$info) {
            return $this->renderState('⚠️', '链接不正确', '分享链接不存在或已被删除。');
        }

        // 先在服务端拦掉明显不可用的状态，避免把校验表单渲染给一个死链接
        if ($info['status'] === DocShareFlowService::SHARE_USED) {
            return $this->renderState('🔒', '该链接已被使用',
                '提取密码已失效。该链接只允许打开一次，如需再次获取文件请联系分享人重新分享。');
        }
        if ($info['status'] === DocShareFlowService::SHARE_EXPIRED) {
            return $this->renderState('⏰', '该链接已过期', '请向分享人索取新的分享链接。');
        }
        if ($info['status'] === DocShareFlowService::SHARE_APPLYING) {
            return $this->renderState('⏳', '分享审批中', '该文件正在走外部分享审批，审批通过后链接才会生效。');
        }
        if ($info['status'] !== DocShareFlowService::SHARE_READY) {
            return $this->renderState('⚠️', '该链接当前不可用', '当前状态：' . $info['status_text']);
        }

        $this->assign('token', $token);
        return $this->fetch('doc_share/view');
    }

    /**
     * 分享基础信息（不含密码与文件地址）
     * GET /dms/doc_share/api_info?t=&lt;token&gt;
     *
     * @return \think\response\Json
     */
    public function apiInfo()
    {
        $token = trim((string) input('t', '', 'trim'));
        if ($token === '') {
            return json(['code' => 400, 'msg' => '参数错误：缺少分享标识']);
        }

        $info = DocShareFlowService::infoByToken($token);
        if (!$info) {
            return json(['code' => 404, 'msg' => '分享链接不存在或已失效']);
        }

        // 只暴露展示所需字段
        unset($info['used_time']);

        return json(['code' => 200, 'msg' => 'success', 'data' => $info]);
    }

    /**
     * 校验提取密码（一次性）
     * POST /dms/doc_share/api_verify { t, password }
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function apiVerify(Request $request)
    {
        if (!$request->isPost()) {
            return json(['code' => 405, 'msg' => '请求方式错误']);
        }

        $token    = trim((string) $request->param('t', '', 'trim'));
        $password = trim((string) $request->param('password', '', 'trim'));

        if ($token === '') {
            return json(['code' => 400, 'msg' => '参数错误：缺少分享标识']);
        }
        if ($password === '') {
            return json(['code' => 400, 'msg' => '请输入提取密码']);
        }

        $result = DocShareFlowService::consume($token, $password, $request->ip());

        \think\Log::info('[DocSharePublic apiVerify] token=' . substr($token, 0, 8) . '*** ip='
            . $request->ip() . ' result=' . $result['code'] . ' ' . $result['msg']);

        return json($result);
    }

    /**
     * 渲染不可用状态页（与分享页共用同一套样式）
     *
     * @param string $icon
     * @param string $title
     * @param string $desc
     * @return \think\Response
     */
    private function renderState($icon, $title, $desc)
    {
        $esc = function ($s) {
            return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        };

        $html = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . $esc($title) . ' - 文件分享</title>'
            . '<style>'
            . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;'
            . 'font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",Arial,sans-serif;'
            . 'background:linear-gradient(135deg,#f5f7fa 0%,#e8ecf3 100%);color:#333;padding:24px;}'
            . '.card{background:#fff;border-radius:12px;padding:44px 36px;max-width:520px;width:100%;'
            . 'text-align:center;box-shadow:0 8px 32px rgba(0,0,0,.08);}'
            . '.icon{font-size:48px;margin-bottom:16px;}'
            . '.title{font-size:20px;font-weight:600;margin-bottom:12px;}'
            . '.desc{font-size:13px;color:#888;line-height:1.9;}'
            . '.brand{margin-top:24px;font-size:12px;color:#ccc;}'
            . '</style></head><body><div class="card">'
            . '<div class="icon">' . $icon . '</div>'
            . '<div class="title">' . $esc($title) . '</div>'
            . '<div class="desc">' . $esc($desc) . '</div>'
            . '<div class="brand">文件安全分享</div>'
            . '</div></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
