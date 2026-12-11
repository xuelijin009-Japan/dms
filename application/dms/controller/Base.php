<?php
namespace app\dms\controller;

use think\Controller;
use think\Session;

/**
 * DMS模块基础控制器
 * 所有需要登录验证的DMS控制器都应继承此类
 * 复用TMS用户体系（els_tms_user表），使用独立的dms_前缀session
 */
class Base extends Controller
{
    /**
     * 初始化方法 - 验证登录状态
     */
    protected function _initialize()
    {
        parent::_initialize();

        // 开发调试模式：true跳过登录验证，false强制登录
        $debugMode = false;

        // 检查登录状态
        if (!$debugMode && !$this->isLogin()) {
            if ($this->request->isAjax()) {
                echo json_encode([
                    'code' => 401,
                    'msg'  => '未登录或登录已过期，请重新登录',
                    'redirect' => '/qrs/login/index'
                ]);
                exit;
            } else {
                $this->redirect('qrs/login/index');
            }
        }

        // 自动分配用户信息到所有视图
        if ($debugMode || $this->isLogin()) {
            $this->assign([
                'current_user_id'       => $debugMode ? 1 : $this->getUserId(),
                'current_username'      => $debugMode ? 'admin' : $this->getUsername(),
                'current_realname'      => $debugMode ? '管理员' : $this->getRealname(),
                'current_department_id' => $debugMode ? 1 : $this->getDepartmentId(),
            ]);
        }
    }

    /**
     * 检查是否已登录
     * @return bool
     */
    protected function isLogin()
    {
        return Session::has('dms_user_id') || Session::has('qrs_user_id');
    }

    /**
     * 获取当前用户ID
     * @return int
     */
    protected function getUserId()
    {
        return Session::get('dms_user_id') ?: Session::get('qrs_user_id') ?: 0;
    }

    /**
     * 获取当前用户名
     * @return string
     */
    protected function getUsername()
    {
        return Session::get('dms_username') ?: Session::get('qrs_username') ?: '';
    }

    /**
     * 获取当前用户真实姓名
     * @return string
     */
    protected function getRealname()
    {
        return Session::get('dms_real_name') ?: Session::get('qrs_real_name') ?: '';
    }

    /**
     * 获取当前用户部门ID
     * @return int|null
     */
    protected function getDepartmentId()
    {
        return Session::get('dms_department_id') ?: Session::get('qrs_department_id');
    }

    /**
     * 获取登录时间
     * @return int
     */
    protected function getLoginTime()
    {
        return Session::get('dms_login_time') ?: Session::get('qrs_login_time');
    }
}
