<?php
namespace app\dms\service;

/**
 * 七牛云对象存储封装
 *
 * 只服务于 DMS 文件外部分享：把本地文件上传到对象存储、生成可访问外链、
 * 在链接被消费后把对象删除。
 *
 * 设计要点：
 *   1) 命名空间 Qiniu 已由 composer（qiniu/php-sdk）自动加载，无需手动 require。
 *   2) 配置统一读 application/config.php 的 qiniu 节点，密钥不散落在业务代码里。
 *   3) 所有方法都不抛异常，统一返回 ['ok'=>bool,'msg'=>string,...]，
 *      让调用方（审批完成回调）可以按业务语义决定是否回滚。
 *
 * Class QiniuStorage
 * @package app\dms\service
 */
class QiniuStorage
{
    /**
     * 读取配置
     *
     * 【为什么不能只读 config('qiniu')】
     *   本项目还有一个 application/extra/qiniu.php，ThinkPHP 的 extra 配置会自动加载并
     *   覆盖主配置里的同名键。那份文件描述的是另一套空间（umfrool / file.iwesee.org），
     *   与本文档分享用的空间（webookscn / oss.hnanjian.com）不是一回事，
     *   直接读 config('qiniu') 会拿到错误的 bucket 与 AK。
     *   因此这里优先读主配置文件 application/config.php 中显式定义的 qiniu 段。
     *
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    public static function conf($key, $default = null)
    {
        static $conf = null;
        if ($conf === null) {
            $conf = self::loadConfig();
        }
        return array_key_exists($key, $conf) ? $conf[$key] : $default;
    }

    /**
     * 从主配置文件中取 qiniu 段（避开 extra/qiniu.php 的覆盖）
     *
     * @return array
     */
    private static function loadConfig()
    {
        $file = (defined('APP_PATH') ? APP_PATH : ROOT_PATH . 'application/') . 'config.php';
        $parsed = [];
        if (is_file($file)) {
            try {
                $main = include $file;
                if (is_array($main) && isset($main['qiniu']) && is_array($main['qiniu'])) {
                    $parsed = $main['qiniu'];
                }
            } catch (\Exception $e) {
                \think\Log::warning('[QiniuStorage loadConfig] ' . $e->getMessage());
            }
        }

        // 主配置里没有时才退回框架配置（兼容只配了 extra 的环境）
        if (empty($parsed)) {
            $parsed = (array) config('qiniu');
        }

        return $parsed;
    }

    /**
     * 是否已完成基本配置
     *
     * @return bool
     */
    public static function isConfigured()
    {
        self::applySslConfig();
        return self::conf('access_key') && self::conf('secret_key')
            && self::conf('bucket') && self::conf('domain');
    }

    /**
     * 让 SDK 的 HTTPS 请求走我们期望的证书策略
     *
     * SDK 内部用 curl 直接请求七牛接口，没有暴露证书参数，因此只能通过 ini 影响：
     *   · ssl_verify = true  → 指定 curl.cainfo 指向 CA 包（找不到则保持系统默认）
     *   · ssl_verify = false → 设置 CURL 环境让校验被跳过不可行，改为依赖 PHP 的
     *                          curl.cainfo 指向 CA 包；若本机确实没有 CA 包，
     *                          则退化为「不校验」，并在日志里留痕
     *
     * 注意：若当前进程的 CA 包缺失（phpstudy 默认未配 curl.cainfo），
     * 校验会失败并导致上传返回 status=-1（SSL certificate problem）。
     *
     * @return void
     */
    private static function applySslConfig()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        if (self::conf('ssl_verify', true) !== false) {
            // 允许通过配置显式提供 CA 包路径
            $ca = (string) self::conf('ssl_ca_file', '');
            if ($ca !== '' && is_file($ca)) {
                @ini_set('curl.cainfo', $ca);
                @ini_set('openssl.cafile', $ca);
            }
            return;
        }

        // 明确要求不校验证书时：SDK 没有开关，只能提示运维配好 CA
        \think\Log::warning('[QiniuStorage] ssl_verify=false 已配置，但七牛 SDK 不提供关闭证书校验的入口；'
            . '请为 PHP 配置 curl.cainfo 指向 CA 包（如 cacert.pem）');
    }

    /**
     * 认证对象
     *
     * @return \Qiniu\Auth
     */
    private static function auth()
    {
        if (!class_exists('\Qiniu\Auth')) {
            throw new \Exception('七牛云 SDK 未安装（vendor/qiniu/php-sdk），请先执行 composer install');
        }
        return new \Qiniu\Auth(
            (string) self::conf('access_key'),
            (string) self::conf('secret_key')
        );
    }

    /**
     * 存储区域配置
     *
     * 七牛控制台上的区域简称与新 SDK 的静态方法名并不一致，
     * 这里做一张显式映射表，避免靠字符串拼接去猜方法名。
     *
     * @return \Qiniu\Region
     */
    private static function region()
    {
        $map = [
            'z0'        => 'regionHuadong',      // 华东（本系统使用）
            'z1'        => 'regionHuabei',       // 华北
            'z2'        => 'regionHuanan',       // 华南
            'cn-east-2' => 'regionHuadong2',     // 华东-浙江2
            'as0'       => 'regionSingapore',    // 新加坡
            'na0'       => 'regionNorthAmerica', // 北美
        ];
        $region   = strtolower((string) self::conf('region', 'z0'));
        $funcName = isset($map[$region]) ? $map[$region] : $map['z0'];

        if (class_exists('\Qiniu\Region') && method_exists('\Qiniu\Region', $funcName)) {
            return call_user_func(['\Qiniu\Region', $funcName]);
        }
        // 极老版本 SDK 只有 Zone 工厂方法
        $zoneMap = [
            'regionHuadong'   => 'zonez0',
            'regionHuabei'    => 'zonez1',
            'regionHuanan'    => 'zonez2',
            'regionHuadong2'  => 'zoneCnEast2',
            'regionSingapore' => 'zoneAs0',
            'regionNorthAmerica' => 'zoneNa0',
        ];
        $zoneFunc = isset($zoneMap[$funcName]) ? $zoneMap[$funcName] : 'zonez0';
        return call_user_func(['\Qiniu\Zone', $zoneFunc]);
    }

    /**
     * 上传本地文件到对象存储
     *
     * @param string $localPath  本地文件绝对路径
     * @param string $key        对象名（如 dms_share/20261202153000_ab12cd.docx）
     * @param string $mime       内容类型
     * @return array ['ok'=>bool,'msg'=>string,'key'=>string]
     */
    public static function uploadFile($localPath, $key, $mime = 'application/octet-stream')
    {
        if (!self::isConfigured()) {
            return ['ok' => false, 'msg' => '七牛云存储未配置，请联系管理员'];
        }
        if (!is_file($localPath)) {
            return ['ok' => false, 'msg' => '待上传的本地文件不存在：' . $localPath];
        }

        try {
            $auth = self::auth();
            $bucket = (string) self::conf('bucket');

            $token = self::buildUploadToken($auth, $bucket, $key);
            $mime  = $mime !== '' ? $mime : 'application/octet-stream';

            // 依次尝试：配置区域的上传域名 → 通用域名 → 其它区域域名。
            // 七牛对不同账号/空间的实际接入点可能不一致，返回
            // 「incorrect region, please use up-xxx.qiniup.com」时换域名重试即可成功，
            // 避免偶发的区域解析差异直接把分享流程打成失败。
            $hosts = self::uploadHosts();
            $lastMsg = '';
            foreach ($hosts as $host) {
                $result = self::doUpload($auth, $bucket, $token, $key, $localPath, $mime, $host);
                if (!empty($result['ok'])) {
                    return $result;
                }
                $lastMsg = $result['msg'];

                // 只有「区域不对 / 域名不可达」才值得换域名重试
                $retryable = (stripos($lastMsg, 'incorrect region') !== false)
                    || (stripos($lastMsg, 'up-') !== false)
                    || (stripos($lastMsg, 'Could not resolve') !== false)
                    || (stripos($lastMsg, 'SSL') !== false)
                    || (stripos($lastMsg, 'status=-1') !== false);
                \think\Log::warning('[QiniuStorage uploadFile] host=' . $host . ' 失败：' . $lastMsg
                    . ($retryable ? '（重试下一个域名）' : ''));
                if (!$retryable) {
                    break;
                }
            }

            return ['ok' => false, 'msg' => $lastMsg !== '' ? $lastMsg : '七牛云上传失败'];
        } catch (\Exception $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /**
     * 候选上传域名（按优先级）
     *
     * @return array
     */
    private static function uploadHosts()
    {
        $region = strtolower((string) self::conf('region', 'z0'));
        $regionHost = [
            'z0'        => 'up.qiniup.com',
            'z1'        => 'up-z1.qiniup.com',
            'z2'        => 'up-z2.qiniup.com',
            'cn-east-2' => 'up-cn-east-2.qiniup.com',
            'as0'       => 'up-as0.qiniup.com',
            'na0'       => 'up-na0.qiniup.com',
        ];
        $list = [];
        if (isset($regionHost[$region])) {
            $list[] = $regionHost[$region];
        }
        $list[] = 'up.qiniup.com';
        foreach ($regionHost as $h) {
            $list[] = $h;
        }
        return array_values(array_unique($list));
    }

    /**
     * 单次上传（指定上传域名）
     *
     * @return array ['ok'=>bool,'msg'=>string,'key'=>string,'raw'=>mixed]
     */
    private static function doUpload($auth, $bucket, $token, $key, $localPath, $mime, $host)
    {
        try {
            $config = new \Qiniu\Config(self::region());
            $config->useHTTPS = true;

            // 七牛 SDK 的 UploadManager 内部固定用 Config 推导域名，
            // 为了切换域名，这里直接走 multipart 上传（与 SDK 行为一致，便于控制 host）
            $url = 'https://' . ltrim($host, '/') . '/';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => [
                    'token' => $token,
                    'key'   => $key,
                    'file'  => new \CURLFile($localPath, $mime, basename($localPath)),
                ],
                CURLOPT_TIMEOUT        => 300,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => (bool) self::conf('ssl_verify', true),
                CURLOPT_SSL_VERIFYHOST => self::conf('ssl_verify', true) ? 2 : 0,
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $cerr = curl_error($ch);
            curl_close($ch);

            if ($cerr !== '') {
                return ['ok' => false, 'msg' => 'status=-1 ' . $cerr . ' (' . $host . ')'];
            }

            $json = json_decode((string) $body, true);
            if ($code === 200 && is_array($json) && isset($json['key'])) {
                return ['ok' => true, 'msg' => '上传成功', 'key' => $json['key'], 'raw' => $json, 'host' => $host];
            }

            $errMsg = '[' . $code . ']';
            if (is_array($json)) {
                $errMsg .= isset($json['error']) ? ' ' . $json['error'] : '';
            } else {
                $errMsg .= ' ' . substr((string) $body, 0, 200);
            }
            return ['ok' => false, 'msg' => $errMsg];
        } catch (\Exception $e) {
            return ['ok' => false, 'msg' => $e->getMessage()];
        }
    }

    /**
     * 生成上传凭证
     *
     * 不用 SDK 的 Auth::uploadToken()：该实现的 copyPolicy 引用了一个未定义的
     * $args 变量，policy 为空时返回 null，导致凭证里丢掉 scope/deadline，
     * 上传端直接回 401 bad token。这里按官方 putPolicy 规范自行拼装：
     *   scope    = bucket:key（指定 key 时不允许上传到其它 key）
     *   deadline = 过期时间戳（秒，1 小时内有效，且不超过 30 天）
     *
     * ⚠️ base64 必须保留 '=' 填充（只做 +/ → -_ 替换，不能 rtrim('=')）：
     *   实测带填充才能被上传端接受，去掉填充会返回 401 bad token。
     *
     * @param \Qiniu\Auth $auth
     * @param string      $bucket
     * @param string      $key
     * @param int         $expires
     * @return string
     */
    private static function buildUploadToken($auth, $bucket, $key, $expires = 3600)
    {
        $policy = [
            'scope'    => $bucket . ':' . ltrim((string) $key, '/'),
            'deadline' => time() + max(60, (int) $expires),
        ];

        $encoded = self::base64UrlPad(json_encode($policy, JSON_UNESCAPED_UNICODE));
        $sign    = self::base64UrlPad(hash_hmac('sha1', $encoded, (string) self::conf('secret_key'), true));

        return (string) self::conf('access_key') . ':' . $sign . ':' . $encoded;
    }

    /**
     * 七牛口径的 base64url（保留 '=' 填充）
     *
     * @param string $data
     * @return string
     */
    private static function base64UrlPad($data)
    {
        return str_replace(['+', '/'], ['-', '_'], base64_encode($data));
    }

    /**
     * 生成对象的外链
     *
     * 私有空间使用带签名（e=过期时间）的下载链接；
     * 公开空间同样签名也无副作用，所以统一走 privateDownloadUrl。
     *
     * @param string $key
     * @return string
     */
    public static function buildUrl($key)
    {
        // 域名可能被写成带协议的形式（如 extra 配置里常见 https://xxx），统一剥掉后按开关拼
        $domain = rtrim((string) self::conf('domain'), '/');
        $domain = preg_replace('#^https?://#i', '', $domain);

        $scheme = self::conf('use_https', true) ? 'https://' : 'http://';
        $base   = $scheme . $domain . '/' . ltrim((string) $key, '/');

        try {
            $expire = (int) self::conf('url_expire', 604800);
            if ($expire <= 0) {
                $expire = 604800;
            }
            return self::auth()->privateDownloadUrl($base, $expire);
        } catch (\Exception $e) {
            \think\Log::warning('[QiniuStorage buildUrl] ' . $e->getMessage());
            return $base;
        }
    }

    /**
     * 删除对象存储上的文件，并刷新 CDN 缓存
     *
     * 【为什么必须刷新 CDN】
     *   本空间挂在七牛 CDN 域名 oss.hnanjian.com 下。对象删除后，CDN 边缘节点上
     *   仍可能缓存着该文件，外链在缓存过期前依然能下载——这会直接破坏
     *   「只允许下载一次」的一次性语义。因此在删除成功后立即对该 URL 做缓存刷新，
     *   让边缘节点下一跳回源拿到 404。
     *
     * 刷新失败不改变「对象已删除」的事实，只记日志（每日额度 500 条，正常够用）。
     *
     * 注意：文件已不存在（612）视为删除成功，保证「一次性消费」可重复安全调用。
     *
     * @param string $key 对象名
     * @return array ['ok'=>bool,'msg'=>string,'cdn_refresh'=>bool]
     */
    public static function deleteFile($key)
    {
        if (!self::isConfigured() || $key === '') {
            return ['ok' => false, 'msg' => '七牛云存储未配置或对象名称为空'];
        }

        try {
            $auth   = self::auth();
            $bucket = (string) self::conf('bucket');
            $config = new \Qiniu\Config(self::region());
            $config->useHTTPS = self::conf('use_https', true) ? true : false;

            $bucketMgr = new \Qiniu\Storage\BucketManager($auth, $config);
            $ret = $bucketMgr->delete($bucket, $key);

            // SDK 兼容两种返回形态：
            //   · 新版 delete() 返回 $err（成功为 null）
            //   · 部分版本返回 [$ret, $err]（成功为 [null, null]）
            $err = null;
            if (is_array($ret)) {
                $err = isset($ret[1]) ? $ret[1] : null;
            } else {
                $err = $ret;
            }

            if ($err !== null) {
                // 612 = no such file，视为已删除
                $errCode = 0;
                if (isset($err->error_code) && $err->error_code !== '') {
                    $errCode = (int) $err->error_code;
                } elseif (isset($err->code) && !is_callable([$err, 'code'])) {
                    $errCode = (int) $err->code;
                }
                if ($errCode !== 612) {
                    return ['ok' => false, 'msg' => self::formatError($err), 'cdn_refresh' => false];
                }
            }

            // 对象已删除（或本就不存在）→ 刷新 CDN 缓存，避免边缘节点继续吐出缓存文件
            $refreshed = self::refreshCdn($key);

            return ['ok' => true, 'msg' => '删除成功', 'cdn_refresh' => $refreshed];
        } catch (\Exception $e) {
            return ['ok' => false, 'msg' => $e->getMessage(), 'cdn_refresh' => false];
        }
    }

    /**
     * 刷新该对象在 CDN 上的缓存（失败只记日志，不影响主流程）
     *
     * @param string $key
     * @return bool
     */
    public static function refreshCdn($key)
    {
        try {
            $scheme = self::conf('use_https', true) ? 'https://' : 'http://';
            $domain = rtrim((string) self::conf('domain'), '/');
            // 刷新时不需要签名参数，按不带参数的原始地址提交
            $url = $scheme . $domain . '/' . ltrim((string) $key, '/');

            $mgr = new \Qiniu\Cdn\CdnManager(self::auth());
            list($ret, $err) = $mgr->refreshUrls([$url]);

            if ($err !== null) {
                \think\Log::warning('[QiniuStorage refreshCdn] URL=' . $url . ' ' . self::formatError($err));
                return false;
            }
            if (!empty($ret['invalidUrls'])) {
                \think\Log::warning('[QiniuStorage refreshCdn] 无效URL ' . json_encode($ret['invalidUrls'], JSON_UNESCAPED_UNICODE));
            }

            \think\Log::info('[QiniuStorage refreshCdn] 已提交缓存刷新 URL=' . $url
                . ' requestId=' . (isset($ret['requestId']) ? $ret['requestId'] : ''));
            return true;
        } catch (\Exception $e) {
            \think\Log::warning('[QiniuStorage refreshCdn] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * 统一的错误格式化
     *
     * 注意：SDK 返回的 Error 对象实际字段是 error / error_code（通过
     * getResponse()->body 拿到），而 code / message 是方法名而不是属性，
     * 用 $err->message 取会得到 null——因此这里逐级兜底。
     *
     * @param mixed $err
     * @return string
     */
    private static function formatError($err)
    {
        if (is_object($err)) {
            $parts = [];

            $code = '';
            if (isset($err->error_code)) {
                $code = (string) $err->error_code;
            } elseif (isset($err->code) && !is_callable([$err, 'code'])) {
                $code = (string) $err->code;
            } elseif (method_exists($err, 'code')) {
                $code = (string) $err->code();
            }

            $msg = '';
            if (isset($err->error) && $err->error !== null && $err->error !== '') {
                $msg = (string) $err->error;
            } elseif (method_exists($err, 'getResponse')) {
                $resp = $err->getResponse();
                if (is_object($resp) && isset($resp->error) && $resp->error !== '') {
                    $msg = (string) $resp->error;
                } elseif (is_array($resp) && isset($resp['body'])) {
                    $msg = (string) $resp['body'];
                }
            }

            if ($code !== '') {
                $parts[] = '[' . $code . ']';
            }
            if ($msg !== '') {
                $parts[] = $msg;
            }
            return trim(implode(' ', $parts)) ?: '七牛云请求失败';
        }
        if (is_array($err)) {
            return isset($err['message']) ? $err['message'] : json_encode($err, JSON_UNESCAPED_UNICODE);
        }
        return (string) $err;
    }

    /**
     * 按扩展名推断 MIME
     *
     * @param string $ext
     * @return string
     */
    public static function mimeOf($ext)
    {
        $map = [
            'doc'  => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls'  => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt'  => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'pdf'  => 'application/pdf',
            'txt'  => 'text/plain',
            'csv'  => 'text/csv',
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'zip'  => 'application/zip',
        ];
        $ext = strtolower(ltrim((string) $ext, '.'));
        return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
    }
}
