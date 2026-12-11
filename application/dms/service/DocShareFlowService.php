<?php
namespace app\dms\service;

use think\Db;

/**
 * GxP 文档外部分享审批流服务
 *
 * 需求链路：
 *   1) 文档详情页点「分享」→ 发起 WF202612020001（分享审批）流程实例；
 *   2) 审批全部通过 → 把文档文件上传一份到七牛云对象存储，生成一次性分享链接与提取密码，
 *      文档详情页的「分享」按钮变为「复制链接」；
 *   3) 外部人员打开分享页 → 输入提取密码校验 → 通过后允许预览/下载；
 *      该次校验成功后密码立即失效（一次性），并删除对象存储上的该文件。
 *
 * 表访问约定：
 *   els_dms_doc_share 的业务键是 doc_id，主键是 id。
 *   Db::name() 会按模型推断把 where('doc_id', x) 当主键条件处理，因此本服务
 *   统一走 table() 并在条件里显式写 doc_id。
 *
 * 与受控打印服务（DocPrintFlowService）的关系：
 *   两者共用同一套流程引擎与实例表（els_workflow_instance / els_workflow_task），
 *   仅 business_type 不同（dms_doc_share），因此审批流转逻辑结构保持一致。
 *
 * Class DocShareFlowService
 * @package app\dms\service
 */
class DocShareFlowService
{
    /** 分享状态表名（不含前缀） */
    const TABLE = 'dms_doc_share';

    /** 分享审批流程编号 */
    const WORKFLOW_CODE = 'WF202612020001';

    /** 业务类型：文档外部分享申请 */
    const BUSINESS_TYPE_SHARE = 'dms_doc_share';

    /** 分享状态：未申请 */
    const SHARE_IDLE = 'idle';
    /** 分享状态：审批中 */
    const SHARE_APPLYING = 'applying';
    /** 分享状态：审批通过，链接可用（等待被消费） */
    const SHARE_READY = 'ready';
    /** 分享状态：已被使用（一次性，密码失效、对象已删除） */
    const SHARE_USED = 'used';
    /** 分享状态：已过期（超过链接有效期） */
    const SHARE_EXPIRED = 'expired';
    /** 分享状态：审批退回 */
    const SHARE_REJECTED = 'rejected';

    /** 分享状态中文 */
    public static $statusText = [
        self::SHARE_IDLE     => '未分享',
        self::SHARE_APPLYING => '分享审批中',
        self::SHARE_READY    => '待提取',
        self::SHARE_USED     => '已提取',
        self::SHARE_EXPIRED  => '已过期',
        self::SHARE_REJECTED => '审批退回',
    ];

    /**
     * 分享状态表查询对象（带 els_ 前缀）
     *
     * @return \think\db\Query
     */
    private static function table()
    {
        return Db::table(ProductionBatchService::prefix(self::TABLE));
    }

    // ========================================================================
    // 发起分享申请
    // ========================================================================

    /**
     * 发起分享申请：发起 WF202612020001
     *
     * @param array  $draft    文档行（需含 id / doc_code / doc_name / doc_version / work_file_path 等）
     * @param int    $userId
     * @param string $userName
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function startShareApply(array $draft, $userId, $userName)
    {
        $docId = isset($draft['id']) ? (int) $draft['id'] : 0;
        if ($docId <= 0) {
            return ['code' => 400, 'msg' => '参数错误：缺少文档ID'];
        }

        // 未配置访问控制（allow_download）的文件不允许外部分享
        if (isset($draft['allow_download']) && (int) $draft['allow_download'] !== 1) {
            return ['code' => 400, 'msg' => '该文件未开启下载权限，不允许外部分享'];
        }

        // 废止流程中的文件不允许外部分享：
        // 分享会把原件上传到对象存储并生成外链，等于放出一份无法回收的副本，
        // 与「废止后必须回收全部副本」的要求直接冲突
        if (DocAbolishFlowService::isDocFrozen($docId)) {
            return ['code' => 400, 'msg' => '该文件处于废止流程中（或已废止），不允许外部分享'];
        }

        $row = self::row($docId);

        if ($row['share_status'] === self::SHARE_APPLYING) {
            return ['code' => 400, 'msg' => '该文件的分享申请正在审批中，请等待审批完成'];
        }

        // 已有可用链接：直接复用，不再重复发起审批（审批通过即上传，链接未消费前不重传）
        if (self::isLinkUsable($row)) {
            return [
                'code' => 200,
                'msg'  => '该文件已有可用的分享链接',
                'data' => self::linkPayload($row, $draft),
            ];
        }

        $workflow = ProductionBatchFlowService::findWorkflow(self::WORKFLOW_CODE);
        if (!$workflow) {
            return ['code' => 404, 'msg' => '审批流程 ' . self::WORKFLOW_CODE . ' 不存在，请联系管理员'];
        }
        if ((int) $workflow['status'] !== 1) {
            return ['code' => 400, 'msg' => '审批流程「' . $workflow['workflow_name'] . '」未发布或已停用'];
        }

        $version = Db::name('workflow_version')
            ->where('workflow_id', (int) $workflow['id'])
            ->where('is_current', 1)
            ->find();

        $path = ProductionBatchFlowService::buildPath((int) $workflow['id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));
        if (empty($approvalNodes)) {
            return ['code' => 400, 'msg' => '审批流程中未配置审批节点'];
        }

        $firstNode = $approvalNodes[0];
        $firstAssignees = ProductionBatchFlowService::assigneeIdsOf($firstNode);
        if (empty($firstAssignees)) {
            return ['code' => 400,
                'msg' => '流程首节点「' . $firstNode['node_name'] . '」未配置审批人员，请先在流程管理中完善'];
        }

        $now  = date('Y-m-d H:i:s');
        $code = 'SH' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);
        $title = '【文件外部分享申请】'
            . (isset($draft['doc_code']) && $draft['doc_code'] !== '' ? $draft['doc_code'] . ' ' : '')
            . (isset($draft['doc_name']) ? $draft['doc_name'] : '');

        // 状态行必须先生成，否则后面的 UPDATE 作用在 0 行上会静默失效
        self::row($docId);

        Db::startTrans();
        try {
            $instanceId = Db::name('workflow_instance')->insertGetId([
                'instance_code'   => $code,
                'workflow_id'     => (int) $workflow['id'],
                'version_id'      => $version ? (int) $version['id'] : 0,
                'business_type'   => self::BUSINESS_TYPE_SHARE,
                'business_id'     => $docId,
                'business_title'  => $title,
                'initiator_id'    => (int) $userId,
                'initiator_name'  => (string) $userName,
                'status'          => 'running',
                'current_node_id' => (int) $firstNode['id'],
                'start_time'      => $now,
                'create_time'     => $now,
                'update_time'     => $now,
            ]);

            // 只为第一个审批节点生成待办（后续节点在 advance 中生成）
            $nameMap = [];
            $users = Db::name('tms_user')->whereIn('id', $firstAssignees)->field('id, real_name, username')->select();
            foreach ($users as $u) {
                $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
            }
            foreach ($firstAssignees as $uid) {
                Db::name('workflow_task')->insert([
                    'instance_id'   => $instanceId,
                    'node_id'       => (int) $firstNode['id'],
                    'task_type'     => 'approval',
                    'assignee_id'   => (int) $uid,
                    'assignee_name' => isset($nameMap[$uid]) ? $nameMap[$uid] : '',
                    'status'        => 'pending',
                    'start_time'    => $now,
                    'create_time'   => $now,
                ]);
            }

            Db::name('workflow_log')->insert([
                'instance_id'   => $instanceId,
                'node_name'     => $firstNode['node_name'],
                'action'        => 'start',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => '申请对外分享文件：' . (isset($draft['doc_code']) ? $draft['doc_code'] : ''),
                'create_time'   => $now,
            ]);

            self::table()->where('doc_id', $docId)->update([
                'share_status'               => self::SHARE_APPLYING,
                'share_apply_user_id'        => (int) $userId,
                'share_apply_user_name'      => (string) $userName,
                'share_apply_time'           => $now,
                'share_workflow_instance_id' => $instanceId,
                'share_returned'             => 0,
                'update_time'                => $now,
            ]);

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocShareFlowService startShareApply] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '发起分享申请失败：' . $e->getMessage()];
        }

        return [
            'code' => 200,
            'msg'  => '已提交分享申请，等待审批通过后生成分享链接',
            'data' => [
                'instance_id'   => $instanceId,
                'instance_code' => $code,
                'first_node'    => $firstNode['node_name'],
                'share_status'  => self::SHARE_APPLYING,
            ],
        ];
    }

    // ========================================================================
    // 审批结果回写
    // ========================================================================

    /**
     * 流程全部通过：上传文件到七牛云并生成分享链接 + 提取密码
     *
     * 放在事务外执行：上传是外部网络操作，不能让它长时间占着数据库事务。
     * 写库成功后再提交状态，上传失败则把状态回写为 rejected 并抛出，让流程走失败分支。
     *
     * @param int $docId
     * @return array ['ok'=>bool,'msg'=>string]
     */
    public static function grant($docId)
    {
        $docId = (int) $docId;
        $now   = date('Y-m-d H:i:s');

        // 1) 取文档与本地文件
        $draft = Db::name('dms_doc_draft')
            ->where('id', $docId)
            ->whereNull('delete_time')
            ->find();
        if (!$draft) {
            return ['ok' => false, 'msg' => '文档不存在或已删除（ID ' . $docId . '）'];
        }

        $localPath = self::locateShareFile($draft);
        if ($localPath === '') {
            return ['ok' => false, 'msg' => '文档没有可供分享的文件（正文与附件均为空）'];
        }

        // 2) 生成唯一对象名与提取密码
        $fileExt = strtolower(pathinfo($localPath, PATHINFO_EXTENSION));
        $objectKey = 'dms_share/' . date('Ymd') . '/' . $docId . '_' . date('His') . '_'
            . substr(md5(uniqid('', true)), 0, 8) . ($fileExt !== '' ? '.' . $fileExt : '');
        $password  = self::randomPassword(6);

        // 3) 上传到七牛云
        $upload = QiniuStorage::uploadFile($localPath, $objectKey, QiniuStorage::mimeOf($fileExt));
        if (empty($upload['ok'])) {
            return ['ok' => false, 'msg' => '上传七牛云失败：' . $upload['msg']];
        }

        // 4) 生成外链并落库
        $fileUrl = QiniuStorage::buildUrl($objectKey);
        $expireAt = date('Y-m-d H:i:s', time() + (int) QiniuStorage::conf('url_expire', 604800));

        // ⚠️ 状态行必须先生成：grant 可能在没走过申请（或申请行被清掉）时被调用，
        //    直接 UPDATE 会作用在 0 行上并静默返回 0，被误判成「写入失败」
        self::row($docId);

        try {
            $affected = self::table()->where('doc_id', $docId)->update([
                'share_status'        => self::SHARE_READY,
                'share_token'         => self::randomToken(),
                'share_password'      => $password,
                'share_object_key'    => $objectKey,
                'share_file_url'      => $fileUrl,
                'share_file_name'     => basename($localPath),
                'share_file_size'     => (int) filesize($localPath),
                'share_file_ext'      => $fileExt,
                'share_expire_time'   => $expireAt,
                'share_grant_time'    => $now,
                'share_used_time'     => null,
                'share_view_count'    => 0,
                'share_download_ok'   => 0,
                'update_time'         => $now,
            ]);

            if (empty($affected)) {
                // 状态行丢了：把刚上传的对象删掉，避免产生孤儿文件
                QiniuStorage::deleteFile($objectKey);
                return ['ok' => false, 'msg' => '分享状态写入失败（文档ID ' . $docId . '），请联系管理员'];
            }
        } catch (\Exception $e) {
            QiniuStorage::deleteFile($objectKey);
            \think\Log::error('[DocShareFlowService grant] ' . $e->getMessage());
            return ['ok' => false, 'msg' => '分享状态写入失败：' . $e->getMessage()];
        }

        return [
            'ok'      => true,
            'msg'     => '审批通过，文件已上传七牛云并生成分享链接',
            'obj_key' => $objectKey,
            'url'     => $fileUrl,
        ];
    }

    /**
     * 流程被退回：清理申请状态（保留历史分享记录，可重新发起）
     *
     * @param int $docId
     * @return bool
     */
    public static function revoke($docId)
    {
        $now = date('Y-m-d H:i:s');
        $affected = self::table()->where('doc_id', (int) $docId)->update([
            'share_status'   => self::SHARE_REJECTED,
            'share_returned' => 1,
            'update_time'    => $now,
        ]);
        return (int) $affected > 0;
    }

    // ========================================================================
    // 一次性消费
    // ========================================================================

    /**
     * 校验提取密码并消费链接（核心一次性逻辑）
     *
     * 成功时在一个事务内：
     *   · 用条件更新把 ready 置为 used（并发下只有一个请求能成功，天然防重放）
     *   · 记录提取人 IP / 时间 / 次数
     * 事务提交后再删除对象存储文件（外部请求不放进事务里）。
     *
     * @param string $token    分享标识
     * @param string $password 用户输入的提取密码
     * @param string $ip
     * @return array ['code'=>int,'msg'=>string,'data'=>array]
     */
    public static function consume($token, $password, $ip = '')
    {
        $token = trim((string) $token);
        if ($token === '') {
            return ['code' => 400, 'msg' => '分享链接不正确'];
        }

        self::ensureTable();

        $row = self::table()->where('share_token', $token)->find();
        if (!$row) {
            return ['code' => 404, 'msg' => '分享链接不存在或已失效'];
        }

        if ($row['share_status'] === self::SHARE_USED) {
            return ['code' => 410, 'msg' => '该分享链接已被使用，提取密码已失效'];
        }
        if ($row['share_status'] !== self::SHARE_READY) {
            return ['code' => 400, 'msg' => '该分享链接当前不可用（状态：'
                . (isset(self::$statusText[$row['share_status']]) ? self::$statusText[$row['share_status']] : $row['share_status']) . '）'];
        }
        if (!empty($row['share_expire_time']) && strtotime($row['share_expire_time']) < time()) {
            self::table()->where('id', (int) $row['id'])->update([
                'share_status'  => self::SHARE_EXPIRED,
                'update_time'   => date('Y-m-d H:i:s'),
            ]);
            return ['code' => 410, 'msg' => '分享链接已过期，请联系分享人重新分享'];
        }

        $input = trim((string) $password);
        if ($input === '') {
            return ['code' => 400, 'msg' => '请输入提取密码'];
        }
        if (!hash_equals((string) $row['share_password'], $input)) {
            return ['code' => 400, 'msg' => '提取密码错误'];
        }

        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            // 条件更新：只有仍是 ready 的行才能被改成 used，保证只被消费一次
            $affected = self::table()
                ->where('id', (int) $row['id'])
                ->where('share_status', self::SHARE_READY)
                ->update([
                    'share_status'      => self::SHARE_USED,
                    'share_used_time'   => $now,
                    'share_used_ip'     => (string) $ip,
                    'share_view_count'  => (int) $row['share_view_count'] + 1,
                    'share_download_ok' => 1,
                    'update_time'       => $now,
                ]);

            if (empty($affected)) {
                Db::rollback();
                return ['code' => 410, 'msg' => '该分享链接已被使用，提取密码已失效'];
            }

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocShareFlowService consume] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '链接校验失败，请稍后重试'];
        }

        // 事务提交后再删对象：删除失败不影响「密码已失效」这一事实，但要记日志便于手工清理
        $delResult = ['ok' => false, 'msg' => '未配置对象名', 'cdn_refresh' => false];
        if (!empty($row['share_object_key'])) {
            $delResult = QiniuStorage::deleteFile($row['share_object_key']);
            if (empty($delResult['ok'])) {
                \think\Log::error('[DocShareFlowService consume] 删除七牛云对象失败 key='
                    . $row['share_object_key'] . ' msg=' . $delResult['msg']);
            }
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', (int) $row['doc_id'])
            ->field('id, doc_code, doc_name, doc_version, drafter_name')
            ->find();

        return [
            'code' => 200,
            'msg'  => '提取成功，链接已失效',
            'data' => [
                'doc_id'        => (int) $row['doc_id'],
                'doc_code'      => $draft ? (string) $draft['doc_code'] : '',
                'doc_name'      => $draft ? (string) $draft['doc_name'] : '',
                'doc_version'   => $draft ? (string) $draft['doc_version'] : '',
                'sharer_name'   => (string) $row['share_apply_user_name'],
                'file_name'     => (string) $row['share_file_name'],
                'file_ext'      => (string) $row['share_file_ext'],
                'file_size'     => (int) $row['share_file_size'],
                'file_url'      => (string) $row['share_file_url'],
                'file_deleted'  => empty($delResult['ok']) ? 0 : 1,
                'cdn_refreshed' => !empty($delResult['cdn_refresh']) ? 1 : 0,
                'used_time'     => $now,
            ],
        ];
    }

    /**
     * 读取分享页基础信息（不含密码、不含文件地址）
     *
     * @param string $token
     * @return array|null
     */
    public static function infoByToken($token)
    {
        $token = trim((string) $token);
        if ($token === '') {
            return null;
        }
        self::ensureTable();

        $row = self::table()->where('share_token', $token)->find();
        if (!$row) {
            return null;
        }

        $draft = Db::name('dms_doc_draft')
            ->where('id', (int) $row['doc_id'])
            ->field('id, doc_code, doc_name, doc_version')
            ->find();

        return [
            'token'         => (string) $row['share_token'],
            'status'        => (string) $row['share_status'],
            'status_text'   => isset(self::$statusText[$row['share_status']])
                ? self::$statusText[$row['share_status']] : (string) $row['share_status'],
            'sharer_name'   => (string) $row['share_apply_user_name'],
            'doc_code'      => $draft ? (string) $draft['doc_code'] : '',
            'doc_name'      => $draft ? (string) $draft['doc_name'] : '',
            'doc_version'   => $draft ? (string) $draft['doc_version'] : '',
            'file_name'     => (string) $row['share_file_name'],
            'expire_time'   => (string) $row['share_expire_time'],
            'used_time'     => (string) $row['share_used_time'],
        ];
    }

    // ========================================================================
    // 查询
    // ========================================================================

    /**
     * 取出详情页展示用的分享状态
     *
     * @param int $docId
     * @return array
     */
    public static function detailState($docId)
    {
        $row  = self::row($docId);
        $status = (string) ($row['share_status'] ?: self::SHARE_IDLE);

        // 过期判断放在读取时做，避免依赖定时任务
        if ($status === self::SHARE_READY
            && !empty($row['share_expire_time'])
            && strtotime($row['share_expire_time']) < time()) {
            $status = self::SHARE_EXPIRED;
        }

        $usable = self::isLinkUsable($row);
        $draft = Db::name('dms_doc_draft')
            ->where('id', (int) $docId)
            ->field('id, doc_code, doc_name, doc_version, drafter_name, drafter_id, create_user_id')
            ->find();

        return [
            'doc_id'        => (int) $docId,
            'status'        => $status,
            'status_text'   => isset(self::$statusText[$status]) ? self::$statusText[$status] : $status,
            'can_copy'      => $usable ? 1 : 0,
            'link'          => $usable ? self::shareLinkPath((string) $row['share_token']) : '',
            'password'      => $usable ? (string) $row['share_password'] : '',
            'sharer_name'   => (string) ($row['share_apply_user_name'] ?: ($draft ? $draft['drafter_name'] : '')),
            'doc_name'      => $draft ? (string) $draft['doc_name'] : '',
            'doc_code'      => $draft ? (string) $draft['doc_code'] : '',
            'doc_version'   => $draft ? (string) $draft['doc_version'] : '',
            'file_name'     => (string) $row['share_file_name'],
            'expire_time'   => (string) $row['share_expire_time'],
            'grant_time'    => (string) $row['share_grant_time'],
            'used_time'     => (string) $row['share_used_time'],
            'returned'      => (int) $row['share_returned'],
            'apply_time'    => (string) $row['share_apply_time'],
            'apply_user_name' => (string) $row['share_apply_user_name'],
            'instance_id'   => (int) $row['share_workflow_instance_id'],
        ];
    }

    /**
     * 复制链接时用的文案
     *
     * 格式：{分享人}给您共享了一个文件{文件名}；下载链接为：{地址}，提取密码为{6位密码}，请尽快打开；只允许下载一次。
     *
     * @param int $docId
     * @return array ['code'=>int,'msg'=>string,'data'=>['text'=>string,'link'=>string,'password'=>string]]
     */
    public static function copyPayload($docId)
    {
        $state = self::detailState($docId);
        if (empty($state['can_copy'])) {
            return ['code' => 400, 'msg' => '当前没有可用的分享链接，请先发起分享申请并等待审批通过', 'data' => $state];
        }

        $sharer   = $state['sharer_name'] !== '' ? $state['sharer_name'] : '文件分享人';
        $fileName = self::displayFileName($state);
        $link     = self::absoluteUrl($state['link']);
        $password = $state['password'];

        $text = $sharer . '给您共享了一个文件' . $fileName
            . '；下载链接为：' . $link
            . '，提取密码为' . $password
            . '，请尽快打开；只允许下载一次。';

        return [
            'code' => 200,
            'msg'  => '已生成分享文案',
            'data' => [
                'text'     => $text,
                'link'     => $link,
                'password' => $password,
                'status'   => $state['status'],
            ],
        ];
    }

    /**
     * 链接是否仍可用（ready 且未过期且已上传成功）
     *
     * @param array $row
     * @return bool
     */
    public static function isLinkUsable(array $row)
    {
        if (($row['share_status'] ?? '') !== self::SHARE_READY) {
            return false;
        }
        if (empty($row['share_token']) || empty($row['share_password'])) {
            return false;
        }
        if (!empty($row['share_expire_time']) && strtotime($row['share_expire_time']) < time()) {
            return false;
        }
        return true;
    }

    /**
     * 分享链接（站内相对路径）
     *
     * @param string $token
     * @return string
     */
    public static function shareLinkPath($token)
    {
        return '/dms/doc_share/view?t=' . rawurlencode((string) $token);
    }

    /**
     * 相对路径转绝对地址
     *
     * @param string $path
     * @return string
     */
    public static function absoluteUrl($path)
    {
        if (preg_match('#^https?://#i', (string) $path)) {
            return (string) $path;
        }
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host   = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
        return $scheme . '://' . $host . $path;
    }

    /**
     * 展示用文件名：优先「文档编号 文档名称 V版本.扩展名」
     *
     * @param array $state detailState() 的返回值
     * @return string
     */
    private static function displayFileName(array $state)
    {
        $name = trim((string) $state['doc_name']);
        $code = trim((string) $state['doc_code']);
        $ver  = trim((string) $state['doc_version']);
        $ext  = trim((string) $state['file_name'] !== '' ? pathinfo($state['file_name'], PATHINFO_EXTENSION) : '');

        $base = trim($code . ' ' . $name);
        if ($base === '') {
            $base = $state['file_name'] !== '' ? $state['file_name'] : '文件';
        }
        if ($ver !== '') {
            $base .= ' ' . $ver;
        }
        if ($ext !== '' && strtolower(pathinfo($base, PATHINFO_EXTENSION)) !== strtolower($ext)) {
            $base .= '.' . $ext;
        }
        return $base;
    }

    /**
     * 分享时读取的源文件
     *
     * 口径与详情页「下载」按钮保持一致：优先首个附件，没有附件时回退正文工作副本。
     *
     * @param array $draft
     * @return string 本地绝对路径，找不到返回空串
     */
    public static function locateShareFile(array $draft)
    {
        $docId = (int) ($draft['id'] ?? 0);

        $attachment = Db::name('dms_doc_draft_attachment')
            ->where('draft_id', $docId)
            ->whereNull('delete_time')
            ->order('sort_order asc, id asc')
            ->find();
        if ($attachment && !empty($attachment['file_path'])) {
            $path = ROOT_PATH . 'public' . DS . ltrim($attachment['file_path'], '/\\');
            if (is_file($path)) {
                return $path;
            }
            \think\Log::warning('[DocShareFlowService locateShareFile] 附件文件不存在: ' . $path);
        }

        if (!empty($draft['work_file_path'])) {
            $path = ROOT_PATH . 'public' . DS . ltrim($draft['work_file_path'], '/\\');
            if (is_file($path)) {
                return $path;
            }
        }

        return '';
    }

    // ========================================================================
    // 审批：按任务处理（通过 / 退回）
    // ========================================================================

    /**
     * 处理一条分享审批任务
     *
     * @param int    $taskId
     * @param int    $userId
     * @param string $userName
     * @param string $action  pass|reject
     * @param string $opinion
     * @return array
     */
    public static function handleTask($taskId, $userId, $userName, $action, $opinion = '')
    {
        $task = Db::name('workflow_task')->where('id', (int) $taskId)->find();
        if (!$task) {
            return ['code' => 404, 'msg' => '审批任务不存在'];
        }
        if ((int) $task['assignee_id'] !== (int) $userId) {
            return ['code' => 403, 'msg' => '该任务不属于当前用户'];
        }
        if ($task['status'] !== 'pending') {
            return ['code' => 400, 'msg' => '该任务已处理，请勿重复操作'];
        }

        $instance = Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->find();
        if (!$instance || $instance['business_type'] !== self::BUSINESS_TYPE_SHARE) {
            return ['code' => 400, 'msg' => '该任务不属于文件分享业务'];
        }

        if ($action === 'reject' && mb_strlen(trim($opinion)) < 2) {
            return ['code' => 400, 'msg' => '退回必须填写原因'];
        }

        $docId    = (int) $instance['business_id'];
        $node     = Db::name('workflow_node')->where('id', (int) $task['node_id'])->find();
        $nodeName = $node ? $node['node_name'] : '';
        $now      = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            if ($action === 'reject') {
                Db::name('workflow_task')->where('id', (int) $taskId)->update([
                    'status'   => 'rejected',
                    'opinion'  => $opinion,
                    'end_time' => $now,
                ]);
                Db::name('workflow_task')
                    ->where('instance_id', (int) $task['instance_id'])
                    ->where('status', 'pending')
                    ->update(['status' => 'cancelled', 'end_time' => $now]);

                Db::name('workflow_instance')->where('id', (int) $task['instance_id'])->update([
                    'status'      => 'rejected',
                    'end_time'    => $now,
                    'update_time' => $now,
                ]);

                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $task['instance_id'],
                    'task_id'       => (int) $taskId,
                    'node_name'     => $nodeName,
                    'action'        => 'reject',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '分享申请退回：' . $opinion,
                    'create_time'   => $now,
                ]);

                self::revoke($docId);

                Db::commit();
                return ['code' => 200, 'msg' => '分享申请已退回，可修改后重新发起'];
            }

            Db::name('workflow_task')->where('id', (int) $taskId)->update([
                'status'   => 'approved',
                'opinion'  => $opinion ?: '同意',
                'end_time' => $now,
            ]);

            Db::name('workflow_log')->insert([
                'instance_id'   => (int) $task['instance_id'],
                'task_id'       => (int) $taskId,
                'node_name'     => $nodeName,
                'action'        => 'approve',
                'operator_id'   => (int) $userId,
                'operator_name' => (string) $userName,
                'remark'        => $opinion ?: '审批通过',
                'create_time'   => $now,
            ]);

            // 同节点是否还有待办（会签场景）
            $remain = Db::name('workflow_task')
                ->where('instance_id', (int) $task['instance_id'])
                ->where('node_id', (int) $task['node_id'])
                ->where('status', 'pending')
                ->count();

            Db::commit();
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocShareFlowService handleTask] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '审批失败：' . $e->getMessage()];
        }

        if ($remain > 0) {
            return ['code' => 200, 'msg' => '审批通过，等待同节点其他审批人处理'];
        }

        return self::advance((int) $task['instance_id'], (int) $task['node_id'], $userId, $userName);
    }

    /**
     * 流转到下一审批节点；无下一节点则整条流程完成（并触发七牛云上传）
     *
     * @param int    $instanceId
     * @param int    $currentNodeId
     * @param int    $userId
     * @param string $userName
     * @return array
     */
    public static function advance($instanceId, $currentNodeId, $userId = 0, $userName = '')
    {
        $instance = Db::name('workflow_instance')->where('id', (int) $instanceId)->find();
        if (!$instance) {
            return ['code' => 404, 'msg' => '流程实例不存在'];
        }

        $path = ProductionBatchFlowService::buildPath((int) $instance['workflow_id']);
        $approvalNodes = array_values(array_filter($path, function ($n) {
            return in_array($n['node_type'], ['approval', 'review'], true);
        }));

        $currentIndex = -1;
        foreach ($approvalNodes as $i => $n) {
            if ((int) $n['id'] === (int) $currentNodeId) {
                $currentIndex = $i;
                break;
            }
        }

        $now   = date('Y-m-d H:i:s');
        $docId = (int) $instance['business_id'];

        // 向后找下一个有处理人的节点（无人节点的跳过，避免流程卡死）
        for ($i = $currentIndex + 1; $i < count($approvalNodes); $i++) {
            $next = $approvalNodes[$i];
            $assignees = ProductionBatchFlowService::assigneeIdsOf($next);
            if (empty($assignees)) {
                continue;
            }

            $nameMap = [];
            $users = Db::name('tms_user')->whereIn('id', $assignees)->field('id, real_name, username')->select();
            foreach ($users as $u) {
                $nameMap[(int) $u['id']] = $u['real_name'] ?: $u['username'];
            }

            Db::startTrans();
            try {
                foreach ($assignees as $uid) {
                    Db::name('workflow_task')->insert([
                        'instance_id'   => (int) $instanceId,
                        'node_id'       => (int) $next['id'],
                        'task_type'     => 'approval',
                        'assignee_id'   => (int) $uid,
                        'assignee_name' => isset($nameMap[$uid]) ? $nameMap[$uid] : '',
                        'status'        => 'pending',
                        'start_time'    => $now,
                        'create_time'   => $now,
                    ]);
                }

                Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                    'current_node_id' => (int) $next['id'],
                    'update_time'     => $now,
                ]);

                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $instanceId,
                    'node_name'     => $next['node_name'],
                    'action'        => 'advance',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '流转到节点：' . $next['node_name'],
                    'create_time'   => $now,
                ]);

                Db::commit();
            } catch (\Exception $e) {
                Db::rollback();
                \think\Log::error('[DocShareFlowService advance] ' . $e->getMessage());
                return ['code' => 500, 'msg' => '流程流转失败：' . $e->getMessage()];
            }

            return ['code' => 200, 'msg' => '审批通过，已流转至「' . $next['node_name'] . '」'];
        }

        // 所有节点通过 → 完成：上传七牛云并生成分享链接
        $grant = self::grant($docId);

        Db::startTrans();
        try {
            if (empty($grant['ok'])) {
                // 上传失败属于「审批通过但落地失败」，流程标记为异常终止，
                // 分享状态回归未分享，允许用户重新发起，避免出现「已通过却没有链接」的静默失败
                Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                    'status'      => 'rejected',
                    'end_time'    => $now,
                    'update_time' => $now,
                ]);
                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $instanceId,
                    'action'        => 'error',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '审批通过，但生成分享链接失败：' . $grant['msg'],
                    'create_time'   => $now,
                ]);
                self::table()->where('doc_id', $docId)->update([
                    'share_status'   => self::SHARE_REJECTED,
                    'share_returned' => 1,
                    'update_time'    => $now,
                ]);
                Db::commit();
            } else {
                Db::name('workflow_instance')->where('id', (int) $instanceId)->update([
                    'status'      => 'completed',
                    'end_time'    => $now,
                    'update_time' => $now,
                ]);
                Db::name('workflow_log')->insert([
                    'instance_id'   => (int) $instanceId,
                    'action'        => 'complete',
                    'operator_id'   => (int) $userId,
                    'operator_name' => (string) $userName,
                    'remark'        => '分享审批全部完成，文件已上传七牛云并生成一次性分享链接',
                    'create_time'   => $now,
                ]);
                Db::commit();
            }
        } catch (\Exception $e) {
            Db::rollback();
            \think\Log::error('[DocShareFlowService complete] ' . $e->getMessage());
            return ['code' => 500, 'msg' => '流程完成处理失败：' . $e->getMessage()];
        }

        if (empty($grant['ok'])) {
            return ['code' => 500, 'msg' => '审批已通过，但生成分享链接失败：' . $grant['msg']];
        }

        return ['code' => 200, 'msg' => '分享审批已通过，文件已上传七牛云，可复制分享链接'];
    }

    // ========================================================================
    // 表与状态行
    // ========================================================================

    /**
     * 带前缀的表名
     *
     * @return string
     */
    public static function tableName()
    {
        return ProductionBatchService::prefix(self::TABLE);
    }

    /**
     * 确保分享状态表存在（首次部署未执行 SQL 时自动建表，避免功能直接不可用）
     *
     * @return void
     */
    public static function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        try {
            Db::execute('CREATE TABLE IF NOT EXISTS `' . self::tableName() . '` ('
                . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT COMMENT \'主键ID\','
                . '`doc_id` int(10) unsigned NOT NULL COMMENT \'文档ID(els_dms_doc_draft.id)\','
                . '`share_status` varchar(20) NOT NULL DEFAULT \'idle\' COMMENT \'分享状态(idle/applying/ready/used/expired/rejected)\','
                . '`share_apply_user_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'分享申请人ID\','
                . '`share_apply_user_name` varchar(50) NOT NULL DEFAULT \'\' COMMENT \'分享申请人姓名\','
                . '`share_apply_time` datetime DEFAULT NULL COMMENT \'分享申请时间\','
                . '`share_workflow_instance_id` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'分享审批流程实例ID\','
                . '`share_returned` tinyint(1) NOT NULL DEFAULT \'0\' COMMENT \'分享申请是否曾被退回\','
                . '`share_token` varchar(64) NOT NULL DEFAULT \'\' COMMENT \'分享标识(链接参数)\','
                . '`share_password` varchar(16) NOT NULL DEFAULT \'\' COMMENT \'6位提取密码\','
                . '`share_object_key` varchar(255) NOT NULL DEFAULT \'\' COMMENT \'七牛云对象名\','
                . '`share_file_url` varchar(1000) NOT NULL DEFAULT \'\' COMMENT \'七牛云外链地址\','
                . '`share_file_name` varchar(255) NOT NULL DEFAULT \'\' COMMENT \'分享文件名\','
                . '`share_file_size` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'文件大小(字节)\','
                . '`share_file_ext` varchar(20) NOT NULL DEFAULT \'\' COMMENT \'文件扩展名\','
                . '`share_expire_time` datetime DEFAULT NULL COMMENT \'分享链接过期时间\','
                . '`share_grant_time` datetime DEFAULT NULL COMMENT \'审批通过并生成链接时间\','
                . '`share_used_time` datetime DEFAULT NULL COMMENT \'被提取(消费)时间\','
                . '`share_used_ip` varchar(64) NOT NULL DEFAULT \'\' COMMENT \'提取人IP\','
                . '`share_view_count` int(10) unsigned NOT NULL DEFAULT \'0\' COMMENT \'有效提取次数\','
                . '`share_download_ok` tinyint(1) NOT NULL DEFAULT \'0\' COMMENT \'是否已成功下载过\','
                . '`create_time` datetime DEFAULT NULL COMMENT \'创建时间\','
                . '`update_time` datetime DEFAULT NULL COMMENT \'更新时间\','
                . 'PRIMARY KEY (`id`),'
                . 'UNIQUE KEY `uk_doc_id` (`doc_id`),'
                . 'KEY `idx_share_token` (`share_token`)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT=\'GxP文档外部分享状态\'');
        } catch (\Exception $e) {
            \think\Log::error('[DocShareFlowService ensureTable] ' . $e->getMessage());
        }
    }

    /**
     * 取（必要时创建）某文档的分享状态行
     *
     * @param int $docId
     * @return array
     */
    public static function row($docId)
    {
        $docId = (int) $docId;
        self::ensureTable();

        $row = self::table()->where('doc_id', $docId)->find();
        if ($row) {
            return $row;
        }

        $now = date('Y-m-d H:i:s');
        try {
            self::table()->insert([
                'doc_id'       => $docId,
                'share_status' => self::SHARE_IDLE,
                'create_time'  => $now,
                'update_time'  => $now,
            ]);
        } catch (\Exception $e) {
            // 并发插入撞唯一键时忽略，下面重新读取即可
            \think\Log::warning('[DocShareFlowService row] ' . $e->getMessage());
        }

        $row = self::table()->where('doc_id', $docId)->find();
        if ($row) {
            return $row;
        }

        // 极端兜底：建表/插入都失败时返回默认态，保证页面不因缺行而报错
        return [
            'doc_id'                     => $docId,
            'share_status'               => self::SHARE_IDLE,
            'share_apply_user_id'        => 0,
            'share_apply_user_name'      => '',
            'share_apply_time'           => null,
            'share_workflow_instance_id' => 0,
            'share_returned'             => 0,
            'share_token'                => '',
            'share_password'             => '',
            'share_object_key'           => '',
            'share_file_url'             => '',
            'share_file_name'            => '',
            'share_file_size'            => 0,
            'share_file_ext'             => '',
            'share_expire_time'          => null,
            'share_grant_time'           => null,
            'share_used_time'            => null,
            'share_used_ip'              => '',
            'share_view_count'           => 0,
            'share_download_ok'          => 0,
        ];
    }

    /**
     * 取当前运行中的分享流程实例
     *
     * @param int $docId
     * @return array|null
     */
    public static function runningInstance($docId)
    {
        return Db::name('workflow_instance')
            ->where('business_type', self::BUSINESS_TYPE_SHARE)
            ->where('business_id', (int) $docId)
            ->whereIn('status', ['pending', 'running'])
            ->order('id desc')
            ->find() ?: null;
    }

    // ========================================================================
    // 工具方法
    // ========================================================================

    /**
     * 生成 6 位数字提取密码
     *
     * @param int $len
     * @return string
     */
    public static function randomPassword($len = 6)
    {
        $len = max(4, min(12, (int) $len));
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= (string) random_int(0, 9);
        }
        // 全 0 之类过于容易被猜到的密码重新生成
        if ((int) $s === 0) {
            return self::randomPassword($len);
        }
        return $s;
    }

    /**
     * 生成不可猜测的分享标识
     *
     * @return string
     */
    public static function randomToken()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Exception $e) {
            return md5(uniqid((string) mt_rand(), true) . microtime(true));
        }
    }

    /**
     * 组装「复制链接」接口的返回内容（已有链接时的快捷复用）
     *
     * @param array $row
     * @param array $draft
     * @return array
     */
    private static function linkPayload(array $row, array $draft)
    {
        return [
            'share_status' => self::SHARE_READY,
            'link'         => self::shareLinkPath((string) $row['share_token']),
            'password'     => (string) $row['share_password'],
            'doc_id'       => (int) ($draft['id'] ?? 0),
            'doc_name'     => (string) ($draft['doc_name'] ?? ''),
        ];
    }
}
