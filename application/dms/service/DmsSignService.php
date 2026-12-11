<?php
namespace app\dms\service;

use think\Db;
use think\Session;

/**
 * DMS 文档审批电子签名服务
 *
 * 与 xdms 的 SignService 的关系：
 *   - 复用同一套签名记录表（els_xdms_signature）与同一套 HMAC 算法，保证全系统验签口径一致；
 *   - 但业务对象不同：xdms 签的是 els_xdms_document，DMS 签的是 els_dms_doc_draft，
 *     因此内容取哈希、业务关联、策略读取都需要按 DMS 的表结构单独适配。
 *
 * 合规依据（GMP / 21 CFR Part 11）：
 *   §11.50  签名须包含：签名人姓名、签名日期时间、签名含义 —— 三者缺一不可
 *   §11.70  签名必须与记录绑定，记录被篡改则签名失效 —— 用内容哈希绑定
 *   §11.100 每人使用唯一账号，不得共用 —— 以登录账号为准，不取前端传值
 *   §11.200 签名时必须重新认证身份，不得复用登录态 —— 强制校验密码
 *   §11.300 密码尝试需有控制 —— 连续失败锁定，且失败也要留痕
 *
 * 安全要点：
 *   - 签名人身份只从 Session 取，绝不信任前端传入的 signer_id；
 *   - 密码错误、账号停用、锁定都记入审计（失败也要留痕，便于追溯异常签名尝试）。
 */
class DmsSignService
{
    /** 签名密钥盐（与 SignService 保持一致，便于统一验签） */
    const SIGN_SALT = 'XDMS::GMP::SIGN::V1';

    /** 连续密码错误锁定阈值 */
    const MAX_FAIL_ATTEMPTS = 5;

    /** 锁定窗口（秒） */
    const LOCK_WINDOW = 900;

    /** 复审结论中文映射（与 DocReviewService 保持一致） */
    public static $reviewConclusionText = [
        'continue' => '继续有效',
        'revise'   => '需要修订',
        'void'     => '建议作废',
    ];

    /**
     * 审批场景签名
     *
     * @param array $opt
     *   draft_id      草稿ID（必需）
     *   action        pass|reject（必需）
     *   task_id       审批任务ID（可选，用于回写）
     *   opinion       审批意见（可选，会一并绑定进签名载荷）
     *   password      签名密码（必需，Part 11 重新认证）
     *   meaning       签名含义（必需，默认按动作取策略值）
     *   reason        重新认证说明（可选）
     * @return array ['code'=>200,'data'=>[...]] 或 ['code'=>4xx,'msg'=>...]
     */
    public static function signApproval(array $opt)
    {
        // ---------- 0. 身份（只信 Session，Part 11 §11.100） ----------
        $userId = (int) (Session::get('dms_user_id') ?: Session::get('qrs_user_id') ?: 0);
        if ($userId <= 0) {
            return ['code' => 401, 'msg' => '未获取到签名人身份，请重新登录后再签名'];
        }

        $draftId = isset($opt['draft_id']) ? (int) $opt['draft_id'] : 0;
        $action  = isset($opt['action']) ? trim((string) $opt['action']) : '';
        if ($draftId <= 0) {
            return ['code' => 400, 'msg' => '缺少草稿ID'];
        }
        if (!in_array($action, ['pass', 'reject'], true)) {
            return ['code' => 400, 'msg' => '签名动作不合法'];
        }

        $bizType = $action === 'pass' ? 'document_approve' : 'document_reject';
        $policy  = self::policy($bizType);

        // 策略要求签名而本次未提供（例如前端被绕过）时直接拒绝
        if ((int) $policy['require_sign'] !== 1) {
            return ['code' => 400, 'msg' => '当前业务未启用电子签名要求'];
        }

        // ---------- 1. 重新认证（§11.200） ----------
        $password = isset($opt['password']) ? (string) $opt['password'] : '';
        if ($password === '') {
            self::logAttempt($userId, $bizType, $draftId, false, '未输入签名密码');
            return ['code' => 400, 'msg' => '电子签名需重新输入密码以确认签名意愿（21 CFR Part 11 §11.200）'];
        }

        $auth = self::authenticate($userId, $password);
        if (!$auth['ok']) {
            self::logAttempt($userId, $bizType, $draftId, false, $auth['msg']);
            return ['code' => 401, 'msg' => $auth['msg']];
        }

        // ---------- 2. 签名含义（§11.50） ----------
        $meaning = isset($opt['meaning']) ? trim((string) $opt['meaning']) : '';
        if ($meaning === '') {
            $meaning = (string) $policy['sign_meaning'];
        }
        if ($meaning === '') {
            $meaning = $action === 'pass' ? '审批-同意' : '审批-驳回';
        }

        // ---------- 3. 内容哈希绑定（§11.70） ----------
        $contentInfo = self::contentOf($draftId);
        if ($contentInfo === null) {
            return ['code' => 404, 'msg' => '草稿不存在或已删除，无法签名'];
        }
        $contentHash = $contentInfo['hash'];

        // ---------- 4. 组装 Manifest ----------
        $signTime = date('Y-m-d H:i:s');
        $user = Db::name('tms_user')->where('id', $userId)->find();
        $signerName  = $user ? $user['real_name'] : '';
        $signerTitle = self::titleOf($userId);

        $opinion = isset($opt['opinion']) ? (string) $opt['opinion'] : '';

        $manifest = [
            'signature_version' => '1.0',
            'biz_type'          => $bizType,
            'biz_id'            => $draftId,
            'task_id'           => isset($opt['task_id']) ? (int) $opt['task_id'] : null,
            'doc_code'          => $contentInfo['doc_code'],
            'doc_name'          => $contentInfo['doc_name'],
            'doc_version'       => $contentInfo['doc_version'],
            'signer_id'         => $userId,
            'signer_account'    => $user ? $user['username'] : '',
            'signer_name'       => $signerName,
            'signer_title'      => $signerTitle,
            'meaning'           => $meaning,
            'opinion_hash'      => $opinion === '' ? '' : hash('sha256', $opinion),
            'auth_method'       => 'password',
            'content_hash'      => $contentHash,
            'content_source'    => $contentInfo['source'],
            'algorithm'         => 'HMAC-SHA256',
            'sign_time'         => $signTime,
            'sign_time_utc'     => gmdate('Y-m-d H:i:s'),
            'ip'                => self::ip(),
            'device'            => self::device(),
            'compliance'        => '21 CFR Part 11 / GMP',
        ];
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE);

        // ---------- 5. 签名值 ----------
        $signatureValue = self::hmac($manifestJson . '|' . $contentHash, $userId);

        // ---------- 6. 可信时间戳（本地 TSA 实现，生产应对接 RFC 3161 TSA） ----------
        $timestampToken = base64_encode(json_encode([
            'tsa'          => 'DMS-Local-TSA',
            'gen_time'     => $signTime,
            'gen_time_utc' => gmdate('Y-m-d H:i:s'),
            'digest'       => hash('sha256', $manifestJson),
            'serial'       => uniqid('ts_', true),
        ], JSON_UNESCAPED_UNICODE));

        $signatureNo = 'SIG' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        $row = [
            'signature_no'    => $signatureNo,
            'biz_type'        => $bizType,
            'biz_id'          => $draftId,
            'document_id'     => null, // DMS 与 xdms 文档表不同，业务关联走 biz_id
            'version_id'      => null,
            'version_no'      => $contentInfo['doc_version'],
            'signer_id'       => $userId,
            'signer_name'     => $signerName,
            'signer_title'    => mb_substr((string) $signerTitle, 0, 120),
            'meaning'         => mb_substr($meaning, 0, 120),
            'auth_method'     => 'password',
            'cert_no'         => null,
            'content_hash'    => $contentHash,
            'signature_value' => $signatureValue,
            'algorithm'       => 'HMAC-SHA256',
            'timestamp_token' => $timestampToken,
            'manifest'        => $manifestJson,
            'ip'              => self::ip(),
            'device'          => self::device(),
            'status'          => 1,
            'verify_result'   => 1,
            'verify_time'     => $signTime,
            'sign_time'       => $signTime,
            'create_time'     => $signTime,
        ];

        $signatureId = (int) Db::name('xdms_signature')->insertGetId($row);
        $row['id'] = $signatureId;

        // ---------- 7. 审计（成功留痕） ----------
        self::audit('sign_success', $draftId, $signatureId, [
            'signature_no' => $signatureNo,
            'meaning'      => $meaning,
            'content_hash' => $contentHash,
        ]);

        self::logAttempt($userId, $bizType, $draftId, true, '', $signatureId);

        return [
            'code' => 200,
            'msg'  => '电子签名成功',
            'data' => [
                'signature_id'   => $signatureId,
                'signature_no'   => $signatureNo,
                'signer_name'    => $signerName,
                'signer_title'   => $signerTitle,
                'meaning'        => $meaning,
                'sign_time'      => $signTime,
                'content_hash'   => $contentHash,
                'algorithm'      => 'HMAC-SHA256',
            ],
        ];
    }

    /**
     * 复审结论签名
     *
     * 与审批签名（signApproval）同一套合规与落库口径，仅业务类型与含义不同：
     *   - biz_type = document_review；
     *   - 签名含义默认「复审结论确认：{结论}」，并把结论绑定进签名 Manifest 备查。
     *
     * @param array $opt
     *   draft_id         草稿ID（必需）
     *   conclusion       复审结论：continue继续有效/revise需要修订/void建议作废（必需）
     *   opinion          复审意见（可选，会一并绑定进签名载荷）
     *   password         签名密码（必需，Part 11 §11.200 重新认证）
     *   meaning          签名含义（可选，默认按结论取）
     *   next_review_date 重置后的下次应复审日期（可选，写进签名载荷备查）
     * @return array
     */
    public static function signReview(array $opt)
    {
        // ---------- 0. 身份（只信 Session，Part 11 §11.100） ----------
        $userId = (int) (Session::get('dms_user_id') ?: Session::get('qrs_user_id') ?: 0);
        if ($userId <= 0) {
            return ['code' => 401, 'msg' => '未获取到签名人身份，请重新登录后再签名'];
        }

        $draftId    = isset($opt['draft_id']) ? (int) $opt['draft_id'] : 0;
        $conclusion = isset($opt['conclusion']) ? trim((string) $opt['conclusion']) : '';
        if ($draftId <= 0) {
            return ['code' => 400, 'msg' => '缺少草稿ID'];
        }
        if (!in_array($conclusion, ['continue', 'revise', 'void'], true)) {
            return ['code' => 400, 'msg' => '复审结论不合法'];
        }

        $bizType = 'document_review';
        $policy  = self::policy($bizType);
        if ((int) $policy['require_sign'] !== 1) {
            return ['code' => 400, 'msg' => '当前业务未启用电子签名要求'];
        }

        // ---------- 1. 重新认证（§11.200） ----------
        $password = isset($opt['password']) ? (string) $opt['password'] : '';
        if ($password === '') {
            self::logAttempt($userId, $bizType, $draftId, false, '未输入签名密码');
            return ['code' => 400, 'msg' => '电子签名需重新输入密码以确认签名意愿（21 CFR Part 11 §11.200）'];
        }
        $auth = self::authenticate($userId, $password);
        if (!$auth['ok']) {
            self::logAttempt($userId, $bizType, $draftId, false, $auth['msg']);
            return ['code' => 401, 'msg' => $auth['msg']];
        }

        // ---------- 2. 签名含义（§11.50） ----------
        $conclusionText = isset(self::$reviewConclusionText[$conclusion]) ? self::$reviewConclusionText[$conclusion] : $conclusion;
        $meaning = isset($opt['meaning']) ? trim((string) $opt['meaning']) : '';
        if ($meaning === '') {
            $meaning = (string) $policy['sign_meaning'];
        }
        if ($meaning === '') {
            $meaning = '复审结论确认：' . $conclusionText;
        }

        $opinion = isset($opt['opinion']) ? (string) $opt['opinion'] : '';
        $extraManifest = [
            'conclusion'       => $conclusion,
            'conclusion_text'  => $conclusionText,
            'next_review_date' => isset($opt['next_review_date']) ? (string) $opt['next_review_date'] : '',
        ];

        return self::writeSignature($userId, $draftId, $bizType, $meaning, $opinion, null, $extraManifest);
    }

    /**
     * 签名落库（复审结论签名使用）
     *
     * 从「内容哈希绑定」到「写签名表 + 审计 + 返回」这一段统一实现，
     * 与 signApproval 的内联逻辑保持完全相同的 Manifest / HMAC / 落库口径，
     * 确保复审签名与审批签名可在同一张签名表（els_xdms_signature）统一验签。
     *
     * @param int    $userId
     * @param int    $draftId
     * @param string $bizType
     * @param string $meaning
     * @param string $opinion
     * @param int    $taskId
     * @param array  $extraManifest 追加进 Manifest 的字段（如复审结论）
     * @return array
     */
    private static function writeSignature($userId, $draftId, $bizType, $meaning, $opinion, $taskId, array $extraManifest = [])
    {
        // ---------- 内容哈希绑定（§11.70） ----------
        $contentInfo = self::contentOf($draftId);
        if ($contentInfo === null) {
            return ['code' => 404, 'msg' => '草稿不存在或已删除，无法签名'];
        }
        $contentHash = $contentInfo['hash'];

        $signTime = date('Y-m-d H:i:s');
        $user = Db::name('tms_user')->where('id', $userId)->find();
        $signerName  = $user ? $user['real_name'] : '';
        $signerTitle = self::titleOf($userId);

        $manifest = array_merge([
            'signature_version' => '1.0',
            'biz_type'          => $bizType,
            'biz_id'            => $draftId,
            'task_id'           => $taskId,
            'doc_code'          => $contentInfo['doc_code'],
            'doc_name'          => $contentInfo['doc_name'],
            'doc_version'       => $contentInfo['doc_version'],
            'signer_id'         => $userId,
            'signer_account'    => $user ? $user['username'] : '',
            'signer_name'       => $signerName,
            'signer_title'      => $signerTitle,
            'meaning'           => $meaning,
            'opinion_hash'      => $opinion === '' ? '' : hash('sha256', $opinion),
            'auth_method'       => 'password',
            'content_hash'      => $contentHash,
            'content_source'    => $contentInfo['source'],
            'algorithm'         => 'HMAC-SHA256',
            'sign_time'         => $signTime,
            'sign_time_utc'     => gmdate('Y-m-d H:i:s'),
            'ip'                => self::ip(),
            'device'            => self::device(),
            'compliance'        => '21 CFR Part 11 / GMP',
        ], $extraManifest);
        $manifestJson = json_encode($manifest, JSON_UNESCAPED_UNICODE);

        $signatureValue = self::hmac($manifestJson . '|' . $contentHash, $userId);

        $timestampToken = base64_encode(json_encode([
            'tsa'          => 'DMS-Local-TSA',
            'gen_time'     => $signTime,
            'gen_time_utc' => gmdate('Y-m-d H:i:s'),
            'digest'       => hash('sha256', $manifestJson),
            'serial'       => uniqid('ts_', true),
        ], JSON_UNESCAPED_UNICODE));

        $signatureNo = 'SIG' . date('YmdHis') . str_pad((string) mt_rand(1, 9999), 4, '0', STR_PAD_LEFT);

        $row = [
            'signature_no'    => $signatureNo,
            'biz_type'        => $bizType,
            'biz_id'          => $draftId,
            'document_id'     => null,
            'version_id'      => null,
            'version_no'      => $contentInfo['doc_version'],
            'signer_id'       => $userId,
            'signer_name'     => $signerName,
            'signer_title'    => mb_substr((string) $signerTitle, 0, 120),
            'meaning'         => mb_substr($meaning, 0, 120),
            'auth_method'     => 'password',
            'cert_no'         => null,
            'content_hash'    => $contentHash,
            'signature_value' => $signatureValue,
            'algorithm'       => 'HMAC-SHA256',
            'timestamp_token' => $timestampToken,
            'manifest'        => $manifestJson,
            'ip'              => self::ip(),
            'device'          => self::device(),
            'status'          => 1,
            'verify_result'   => 1,
            'verify_time'     => $signTime,
            'sign_time'       => $signTime,
            'create_time'     => $signTime,
        ];

        $signatureId = (int) Db::name('xdms_signature')->insertGetId($row);
        $row['id'] = $signatureId;

        self::audit('sign_success', $draftId, $signatureId, [
            'signature_no' => $signatureNo,
            'meaning'      => $meaning,
            'content_hash' => $contentHash,
        ]);

        self::logAttempt($userId, $bizType, $draftId, true, '', $signatureId);

        return [
            'code' => 200,
            'msg'  => '电子签名成功',
            'data' => [
                'signature_id'   => $signatureId,
                'signature_no'   => $signatureNo,
                'signer_name'    => $signerName,
                'signer_title'   => $signerTitle,
                'meaning'        => $meaning,
                'sign_time'      => $signTime,
                'content_hash'   => $contentHash,
                'algorithm'      => 'HMAC-SHA256',
            ],
        ];
    }

    /**
     * 校验某个审批任务上的签名是否仍然有效（§11.70：内容被改则签名失效）
     *
     * @param array $task 审批任务行
     * @return array ['valid'=>bool, 'msg'=>string]
     */
    public static function verifyTaskSignature(array $task)
    {
        if (empty($task['signature_id'])) {
            return ['valid' => false, 'msg' => '该审批节点缺少电子签名'];
        }

        $sig = Db::name('xdms_signature')->where('id', (int) $task['signature_id'])->find();
        if (!$sig) {
            return ['valid' => false, 'msg' => '签名记录不存在'];
        }
        if ((int) $sig['status'] !== 1) {
            return ['valid' => false, 'msg' => '签名已作废：' . $sig['revoke_reason']];
        }

        // 1. 签名值自校验
        $expect = self::hmac($sig['manifest'] . '|' . $sig['content_hash'], (int) $sig['signer_id']);
        if (!hash_equals($expect, (string) $sig['signature_value'])) {
            return ['valid' => false, 'msg' => '签名值校验失败，签名数据可能被篡改'];
        }

        // 2. 内容哈希比对
        $current = self::contentOf((int) $sig['biz_id']);
        if ($current !== null && $current['hash'] !== $sig['content_hash']) {
            return ['valid' => false, 'msg' => '签名后文档内容已被修改，原签名失效'];
        }

        return ['valid' => true, 'msg' => '签名有效'];
    }

    /**
     * 取草稿内容哈希
     *
     * 取哈希的口径必须稳定，否则「签名时算一次、验签时算另一次」会天然不匹配。
     * 这里统一为：优先正文 content_hash，其次现场计算 content_body 的 sha256。
     *
     * @param int $draftId
     * @return array|null ['hash','doc_code','doc_name','doc_version','source']
     */
    public static function contentOf($draftId)
    {
        $draft = Db::name('dms_doc_draft')->where('id', $draftId)->where('delete_time', null)->find();
        if (!$draft) {
            return null;
        }

        $content = Db::name('dms_doc_draft_content')->where('draft_id', $draftId)->find();

        $hash = '';
        $source = '';
        if ($content) {
            if (!empty($content['content_hash'])) {
                $hash = (string) $content['content_hash'];
                $source = 'content_hash';
            } elseif (isset($content['content_body']) && $content['content_body'] !== '') {
                $hash = hash('sha256', (string) $content['content_body']);
                $source = 'content_body';
            }
        }

        // 正文为空（如刚建的草稿）时，退回用文档元数据哈希，避免签出空哈希
        if ($hash === '') {
            $hash = hash('sha256', implode('|', [
                (string) $draft['doc_code'],
                (string) $draft['doc_name'],
                (string) $draft['doc_version'],
            ]));
            $source = 'metadata';
        }

        return [
            'hash'        => $hash,
            'source'      => $source,
            'doc_code'    => $draft['doc_code'],
            'doc_name'    => $draft['doc_name'],
            'doc_version' => $draft['doc_version'],
        ];
    }

    /** 读取签名策略 */
    public static function policy($bizType)
    {
        try {
            $p = Db::name('xdms_signature_policy')->where('biz_type', $bizType)->where('status', 1)->find();
            if ($p) {
                return $p;
            }
        } catch (\Exception $e) {
            // 表不存在时退回默认
        }
        return [
            'require_sign'    => 1,
            'require_mfa'     => 0,
            'require_meaning' => 1,
            'sign_meaning'    => '',
        ];
    }

    /**
     * 重新认证（§11.200）
     * 含连续失败锁定（§11.300）
     */
    private static function authenticate($userId, $password)
    {
        $user = Db::name('tms_user')->where('id', $userId)->find();
        if (!$user) {
            return ['ok' => false, 'msg' => '签名人账号不存在'];
        }
        if (isset($user['is_deleted']) && (int) $user['is_deleted'] === 1) {
            return ['ok' => false, 'msg' => '签名人账号已删除，不能签名'];
        }
        if ((int) $user['status'] !== 1) {
            return ['ok' => false, 'msg' => '签名人账号已停用，不能签名'];
        }
        if (isset($user['login_lock']) && (int) $user['login_lock'] === 1) {
            return ['ok' => false, 'msg' => '签名人账号已锁定，请联系管理员解锁'];
        }

        // 近期失败次数过多则暂时拒绝
        $recentFails = self::recentFailCount($userId);
        if ($recentFails >= self::MAX_FAIL_ATTEMPTS) {
            return [
                'ok'  => false,
                'msg' => '连续签名密码错误次数过多，请 ' . (int) (self::LOCK_WINDOW / 60) . ' 分钟后重试',
            ];
        }

        if (!self::checkPassword($password, $user['password'])) {
            return ['ok' => false, 'msg' => '签名密码错误，签名失败'];
        }

        return ['ok' => true, 'msg' => ''];
    }

    /** 统计窗口内失败次数（从审计日志读，避免另建表） */
    private static function recentFailCount($userId)
    {
        try {
            $since = date('Y-m-d H:i:s', time() - self::LOCK_WINDOW);
            return (int) Db::name('xdms_audit_trail')
                ->where('module', 'signature')
                ->where('action', 'sign_failed')
                ->where('user_id', $userId)
                ->where('create_time', '>=', $since)
                ->count();
        } catch (\Exception $e) {
            return 0;
        }
    }

    /** 密码校验（兼容 password_hash / md5 / sha1 / 历史明文） */
    public static function checkPassword($input, $stored)
    {
        $stored = (string) $stored;
        if ($stored === '') {
            return false;
        }
        if (strlen($stored) > 20 && (strpos($stored, '$2y$') === 0 || strpos($stored, '$2a$') === 0 || strpos($stored, '$argon') === 0)) {
            return password_verify($input, $stored);
        }
        if (strlen($stored) === 32 && ctype_xdigit($stored)) {
            return hash_equals(strtolower($stored), md5($input));
        }
        if (strlen($stored) === 40 && ctype_xdigit($stored)) {
            return hash_equals(strtolower($stored), sha1($input));
        }
        return hash_equals($stored, (string) $input);
    }

    /** 取用户岗位（用于签名 Manifest 的 signer_title） */
    private static function titleOf($userId)
    {
        try {
            $row = Db::query(
                "SELECT p.position_name
                 FROM els_tms_user_position up
                 LEFT JOIN els_tms_position p ON up.position_id = p.id
                 WHERE up.user_id = ? LIMIT 1",
                [(int) $userId]
            );
            if (!empty($row) && !empty($row[0]['position_name'])) {
                return $row[0]['position_name'];
            }
        } catch (\Exception $e) {
            // 表结构不符时忽略，岗位仅作辅助信息
        }
        return '';
    }

    /** 计算签名值 */
    private static function hmac($payload, $userId)
    {
        return hash_hmac('sha256', $payload, self::SIGN_SALT . '|user:' . $userId);
    }

    /** 写审计（复用 xdms AuditService，保持哈希链一致） */
    private static function audit($action, $draftId, $signatureId, array $extra = [])
    {
        try {
            \app\xdms\service\AuditService::log([
                'module'      => 'signature',
                'action'      => $action,
                'table'       => 'xdms_signature',
                'record_id'   => $signatureId,
                'record_code' => isset($extra['signature_no']) ? $extra['signature_no'] : ('draft#' . $draftId),
                'new'         => isset($extra['meaning']) ? $extra['meaning'] : null,
                'reason'      => 'DMS 审批电子签名：' . (isset($extra['content_hash']) ? 'hash=' . substr($extra['content_hash'], 0, 16) : ''),
            ]);
        } catch (\Exception $e) {
            \think\Log::error('[DmsSignService] 审计写入失败: ' . $e->getMessage());
        }
    }

    /** 签名尝试日志（失败也记录，§11.300） */
    private static function logAttempt($userId, $bizType, $bizId, $success, $reason, $signatureId = 0)
    {
        try {
            \app\xdms\service\AuditService::log([
                'module'      => 'signature',
                'action'      => $success ? 'sign_success' : 'sign_failed',
                'table'       => 'dms_doc_approval_task',
                'record_id'   => $signatureId ?: 0,
                'record_code' => $bizType . '#draft' . $bizId,
                'new'         => $success ? '成功' : '失败',
                'reason'      => $reason ?: '认证方式：password',
            ]);
        } catch (\Exception $e) {
            \think\Log::error('[DmsSignService] 签名日志写入失败: ' . $e->getMessage());
        }
    }

    private static function ip()
    {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($parts[0]);
        }
        return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '';
    }

    private static function device()
    {
        return mb_substr(isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '', 0, 200);
    }
}
