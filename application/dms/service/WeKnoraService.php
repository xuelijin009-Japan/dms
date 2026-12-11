<?php
namespace app\dms\service;

use think\Db;

/**
 * WeKnora 知识库服务封装
 *
 * 统一负责与 WeKnora HTTP API（默认 http://127.0.0.1:9100/api/v1）交互：
 *   - 知识库/文档读取、文件上传、解析进度轮询
 *   - 智能对话（SSE 流式）与会话管理
 *   - Wiki 页面搜索与读取
 *
 * 设计要点：
 *   1) API Key 只保存在服务端（application/config.php 的 weknora 节点或 extra/weknora.php），
 *      前端请求一律走本项目的 /dms/knowledge/* 代理路由，永不暴露 Key。
 *   2) 所有方法统一返回 ['ok'=>bool, 'data'=>mixed, 'msg'=>string]，不向外抛异常。
 *   3) 用 curl 实现请求，SSE 流用回调透传，避免一次性缓冲导致前端无输出。
 */
class WeKnoraService
{
    /** @var array 生效配置 */
    private static $conf = null;

    /**
     * 读取配置（优先 extra/weknora.php，其次 config.php 的 weknora 节点）
     *
     * @return array
     */
    public static function conf()
    {
        if (self::$conf !== null) {
            return self::$conf;
        }

        $defaults = [
            'base_url'       => 'http://127.0.0.1:9100/api/v1',
            'api_key'        => '',
            'gmp_kb_name'    => 'GMP知识库',
            'gmp_kb_id'      => '',       // 留空则按名称自动解析
            'folder_prefix'  => 'GxP生效文档',
            'timeout'        => 120,
            'chat_timeout'   => 300,
        ];

        $conf = $defaults;

        // 1) application/extra/weknora.php
        $extraFile = (defined('APP_PATH') ? APP_PATH : ROOT_PATH . 'application/') . 'extra/weknora.php';
        if (is_file($extraFile)) {
            $parsed = include $extraFile;
            if (is_array($parsed)) {
                $conf = array_merge($conf, $parsed);
            }
        }

        self::$conf = $conf;
        return $conf;
    }

    /**
     * 是否已完成基本配置
     *
     * @return bool
     */
    public static function isConfigured()
    {
        $c = self::conf();
        return !empty($c['base_url']) && !empty($c['api_key']);
    }

    /**
     * 拼接完整 URL
     *
     * @param string $path 例如 /knowledge-bases
     * @return string
     */
    private static function url($path)
    {
        $c = self::conf();
        return rtrim($c['base_url'], '/') . '/' . ltrim($path, '/');
    }

    // ========================================================================
    // 基础请求
    // ========================================================================

    /**
     * 发起一次 JSON 请求
     *
     * @param string $method GET/POST/PUT/DELETE/PATCH
     * @param string $path   相对 /api/v1 的路径
     * @param array  $body   请求体（GET 时作为 query）
     * @param array  $opt    额外选项：timeout
     * @return array ['ok'=>bool,'code'=>int,'data'=>mixed,'msg'=>string]
     */
    public static function request($method, $path, $body = [], $opt = [])
    {
        $c = self::conf();
        if (empty($c['api_key'])) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'msg' => 'WeKnora API Key 未配置'];
        }

        $method = strtoupper($method);
        $url    = self::url($path);
        $ch     = curl_init();

        $headers = [
            'X-API-Key: ' . $c['api_key'],
            'Accept: application/json',
        ];

        if ($method === 'GET' && !empty($body)) {
            $url .= (strpos($url, '?') === false ? '?' : '&') . http_build_query($body);
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, isset($opt['timeout']) ? $opt['timeout'] : $c['timeout']);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

        if ($method !== 'GET') {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'msg' => '连接 WeKnora 失败：' . $err];
        }

        $json = json_decode($raw, true);
        if (!is_array($json)) {
            return ['ok' => false, 'code' => $code, 'data' => $raw, 'msg' => 'WeKnora 返回非 JSON 内容（HTTP ' . $code . '）'];
        }

        if ($code >= 200 && $code < 300) {
            return [
                'ok'   => true,
                'code' => $code,
                'data' => isset($json['data']) ? $json['data'] : $json,
                'msg'  => isset($json['message']) ? $json['message'] : 'ok',
                'meta' => $json,
            ];
        }

        // 错误结构：{success:false, error:{code,message}} 或 {"error":"..."}
        $msg = '';
        if (isset($json['error'])) {
            $msg = is_array($json['error'])
                ? (isset($json['error']['message']) ? $json['error']['message'] : json_encode($json['error'], JSON_UNESCAPED_UNICODE))
                : $json['error'];
        } elseif (isset($json['message'])) {
            $msg = $json['message'];
        }

        return [
            'ok'   => false,
            'code' => $code,
            'data' => isset($json['data']) ? $json['data'] : null,
            'msg'  => $msg ?: ('WeKnora 请求失败（HTTP ' . $code . '）'),
            'meta' => $json,
        ];
    }

    // ========================================================================
    // 知识库
    // ========================================================================

    /**
     * 知识库列表
     *
     * @return array
     */
    public static function listKnowledgeBases()
    {
        $r = self::request('GET', '/knowledge-bases');
        if (!$r['ok']) {
            return $r;
        }
        $list = is_array($r['data']) ? $r['data'] : [];
        $out  = [];
        foreach ($list as $kb) {
            $out[] = [
                'id'              => isset($kb['id']) ? $kb['id'] : '',
                'name'            => isset($kb['name']) ? $kb['name'] : '',
                'description'     => isset($kb['description']) ? $kb['description'] : '',
                'type'            => isset($kb['type']) ? $kb['type'] : 'document',
                'knowledge_count' => isset($kb['knowledge_count']) ? (int) $kb['knowledge_count'] : 0,
                'chunk_count'     => isset($kb['chunk_count']) ? (int) $kb['chunk_count'] : 0,
                'capabilities'    => isset($kb['capabilities']) ? $kb['capabilities'] : [],
                'updated_at'      => isset($kb['updated_at']) ? $kb['updated_at'] : '',
            ];
        }
        return ['ok' => true, 'data' => $out, 'msg' => 'ok'];
    }

    /**
     * 获取 GMP 知识库 ID（配置优先，其次按名称匹配）
     *
     * @param bool $refresh 强制刷新缓存
     * @return array ['ok'=>bool,'data'=>['id'=>..,'name'=>..],'msg'=>..]
     */
    public static function resolveGmpKb($refresh = false)
    {
        static $cache = null;
        if (!$refresh && $cache !== null) {
            return $cache;
        }

        $c = self::conf();

        // 1) 配置里直接给了 ID 的，先用详情接口验证
        if (!empty($c['gmp_kb_id'])) {
            $r = self::request('GET', '/knowledge-bases/' . rawurlencode($c['gmp_kb_id']));
            if ($r['ok'] && is_array($r['data']) && !empty($r['data']['id'])) {
                $kb = $r['data'];
                $cache = ['ok' => true, 'msg' => 'ok', 'data' => [
                    'id'   => $kb['id'],
                    'name' => isset($kb['name']) ? $kb['name'] : $c['gmp_kb_name'],
                ]];
                return $cache;
            }
        }

        // 2) 按名称匹配
        $r = self::listKnowledgeBases();
        if (!$r['ok']) {
            return $r;
        }
        $target = isset($c['gmp_kb_name']) ? $c['gmp_kb_name'] : 'GMP知识库';
        foreach ($r['data'] as $kb) {
            if (trim($kb['name']) === trim($target)) {
                $cache = ['ok' => true, 'msg' => 'ok', 'data' => ['id' => $kb['id'], 'name' => $kb['name']]];
                return $cache;
            }
        }

        // 3) 名称包含匹配（兜底，避免因全角/半角差异找不到）
        foreach ($r['data'] as $kb) {
            if (mb_stripos($kb['name'], 'GMP') !== false) {
                $cache = ['ok' => true, 'msg' => '按名称模糊匹配', 'data' => ['id' => $kb['id'], 'name' => $kb['name']]];
                return $cache;
            }
        }

        return ['ok' => false, 'data' => null, 'msg' => '未找到名为「' . $target . '」的知识库'];
    }

    /**
     * 知识库详情
     *
     * @param string $kbId
     * @return array
     */
    public static function getKnowledgeBase($kbId)
    {
        return self::request('GET', '/knowledge-bases/' . rawurlencode($kbId));
    }

    // ========================================================================
    // 文档（知识）管理
    // ========================================================================

    /**
     * 分页列出知识库下的文档
     *
     * @param string $kbId
     * @param array  $params page/page_size/keyword/folder_path/folder_recursive
     * @return array
     */
    public static function listKnowledge($kbId, $params = [])
    {
        $q = [
            'page'      => isset($params['page']) ? (int) $params['page'] : 1,
            'page_size' => isset($params['page_size']) ? (int) $params['page_size'] : 20,
        ];
        foreach (['keyword', 'folder_path', 'file_type', 'parse_status', 'source'] as $k) {
            if (isset($params[$k]) && $params[$k] !== '') {
                $q[$k] = $params[$k];
            }
        }
        if (!empty($params['folder_recursive'])) {
            $q['folder_recursive'] = 'true';
        }

        $r = self::request('GET', '/knowledge-bases/' . rawurlencode($kbId) . '/knowledge', $q);
        if (!$r['ok']) {
            return $r;
        }

        $list = is_array($r['data']) ? $r['data'] : [];
        $out  = [];
        foreach ($list as $k) {
            $out[] = [
                'id'           => isset($k['id']) ? $k['id'] : '',
                'title'        => isset($k['title']) ? $k['title'] : '',
                'file_name'    => isset($k['file_name']) ? $k['file_name'] : '',
                'folder_path'  => isset($k['folder_path']) ? $k['folder_path'] : '',
                'file_type'    => isset($k['file_type']) ? $k['file_type'] : '',
                'file_size'    => isset($k['file_size']) ? (int) $k['file_size'] : 0,
                'parse_status' => isset($k['parse_status']) ? $k['parse_status'] : '',
                'summary_status' => isset($k['summary_status']) ? $k['summary_status'] : '',
                'description'  => isset($k['description']) ? $k['description'] : '',
                'created_at'   => isset($k['created_at']) ? $k['created_at'] : '',
                'updated_at'   => isset($k['updated_at']) ? $k['updated_at'] : '',
                'error_message' => isset($k['error_message']) ? $k['error_message'] : '',
            ];
        }

        $meta = isset($r['meta']) ? $r['meta'] : [];
        return [
            'ok'   => true,
            'data' => [
                'list'      => $out,
                'total'     => isset($meta['total']) ? (int) $meta['total'] : count($out),
                'page'      => isset($meta['page']) ? (int) $meta['page'] : $q['page'],
                'page_size' => isset($meta['page_size']) ? (int) $meta['page_size'] : $q['page_size'],
            ],
            'msg'  => 'ok',
        ];
    }

    /**
     * 上传本地文件到知识库
     *
     * @param string $kbId
     * @param string $filePath  绝对路径
     * @param string $fileName  知识库内的相对路径（可含目录，如 GxP生效文档/SOP/xxx.docx）
     * @param array  $metadata  自定义元数据
     * @param array  $fields    其他 multipart 字段
     * @return array
     */
    public static function uploadFile($kbId, $filePath, $fileName = '', $metadata = [], $fields = [])
    {
        $c = self::conf();
        if (!is_file($filePath)) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'msg' => '本地文件不存在：' . $filePath];
        }

        $post = [
            'file' => new \CURLFile($filePath, '', basename($filePath)),
        ];
        if ($fileName !== '') {
            $post['fileName'] = $fileName;
        }
        if (!empty($metadata)) {
            $post['metadata'] = json_encode($metadata, JSON_UNESCAPED_UNICODE);
        }
        foreach ($fields as $k => $v) {
            $post[$k] = is_bool($v) ? ($v ? 'true' : 'false') : $v;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, self::url('/knowledge-bases/' . rawurlencode($kbId) . '/knowledge/file'));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
        curl_setopt($ch, CURLOPT_TIMEOUT, isset($c['upload_timeout']) && $c['upload_timeout'] ? (int) $c['upload_timeout'] : 600);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-API-Key: ' . $c['api_key'], 'Accept: application/json']);

        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return ['ok' => false, 'code' => 0, 'data' => null, 'msg' => '上传失败（连接错误）：' . $err];
        }
        $json = json_decode($raw, true);

        // 409 表示重复文件，data 中带已存在的知识，按「已存在」处理
        if ($code === 409) {
            $exist = is_array($json) && isset($json['data']) ? $json['data'] : null;
            return [
                'ok'       => false,
                'code'     => 409,
                'data'     => $exist,
                'msg'      => '文档已存在（重复上传）',
                'duplicate' => true,
            ];
        }

        if ($code >= 200 && $code < 300 && is_array($json)) {
            return ['ok' => true, 'code' => $code, 'data' => isset($json['data']) ? $json['data'] : $json, 'msg' => 'ok'];
        }

        $msg = '';
        if (is_array($json) && isset($json['error'])) {
            $msg = is_array($json['error'])
                ? (isset($json['error']['message']) ? $json['error']['message'] : json_encode($json['error'], JSON_UNESCAPED_UNICODE))
                : $json['error'];
        }
        return ['ok' => false, 'code' => $code, 'data' => $json, 'msg' => $msg ?: ('上传失败（HTTP ' . $code . '）')];
    }

    /**
     * 删除知识
     *
     * @param string $knowledgeId
     * @return array
     */
    public static function deleteKnowledge($knowledgeId)
    {
        return self::request('DELETE', '/knowledge/' . rawurlencode($knowledgeId));
    }

    /**
     * 知识库目录树
     *
     * @param string $kbId
     * @return array
     */
    public static function listFolders($kbId)
    {
        return self::request('GET', '/knowledge-bases/' . rawurlencode($kbId) . '/knowledge/folders');
    }

    // ========================================================================
    // 检索
    // ========================================================================

    /**
     * 知识检索（与会话问答同一条检索链路）
     *
     * @param string $query
     * @param array  $kbIds
     * @param int    $matchCount
     * @return array
     */
    public static function knowledgeSearch($query, $kbIds, $matchCount = 5)
    {
        $r = self::request('POST', '/knowledge-search', [
            'query'              => $query,
            'knowledge_base_ids' => array_values($kbIds),
            'match_count'        => (int) $matchCount,
        ]);
        if (!$r['ok']) {
            return $r;
        }
        return ['ok' => true, 'msg' => 'ok', 'data' => self::normalizeRefs($r['data'])];
    }

    /**
     * 归一化引用/检索结果
     *
     * @param mixed $list
     * @return array
     */
    public static function normalizeRefs($list)
    {
        if (!is_array($list)) {
            return [];
        }
        $out = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = [
                'id'              => isset($item['id']) ? $item['id'] : '',
                'content'         => isset($item['content']) ? $item['content'] : '',
                'knowledge_id'    => isset($item['knowledge_id']) ? $item['knowledge_id'] : '',
                'knowledge_title' => isset($item['knowledge_title']) ? $item['knowledge_title'] : '',
                'score'           => isset($item['score']) ? round((float) $item['score'], 4) : null,
                'chunk_type'      => isset($item['chunk_type']) ? $item['chunk_type'] : 'text',
                'knowledge_base_id' => isset($item['knowledge_base_id']) ? $item['knowledge_base_id'] : '',
            ];
        }
        return $out;
    }

    // ========================================================================
    // 会话与对话
    // ========================================================================

    /**
     * 创建会话
     *
     * @param string $title
     * @return array
     */
    public static function createSession($title = '')
    {
        $body = [];
        if ($title !== '') {
            $body['title'] = $title;
        }
        return self::request('POST', '/sessions', $body);
    }

    /**
     * 会话列表
     *
     * @param int $page
     * @param int $pageSize
     * @return array
     */
    public static function listSessions($page = 1, $pageSize = 30)
    {
        $r = self::request('GET', '/sessions', ['page' => $page, 'page_size' => $pageSize]);
        if (!$r['ok']) {
            return $r;
        }
        $list = is_array($r['data']) ? $r['data'] : [];
        $out  = [];
        foreach ($list as $s) {
            $out[] = [
                'id'         => isset($s['id']) ? $s['id'] : '',
                'title'      => isset($s['title']) ? $s['title'] : '未命名会话',
                'created_at' => isset($s['created_at']) ? $s['created_at'] : '',
                'updated_at' => isset($s['updated_at']) ? $s['updated_at'] : '',
            ];
        }
        $meta = isset($r['meta']) ? $r['meta'] : [];
        return ['ok' => true, 'msg' => 'ok', 'data' => [
            'list'  => $out,
            'total' => isset($meta['total']) ? (int) $meta['total'] : count($out),
        ]];
    }

    /**
     * 删除会话
     *
     * @param string $sessionId
     * @return array
     */
    public static function deleteSession($sessionId)
    {
        return self::request('DELETE', '/sessions/' . rawurlencode($sessionId));
    }

    /**
     * 加载会话历史消息
     *
     * @param string $sessionId
     * @param int    $limit
     * @return array
     */
    public static function loadMessages($sessionId, $limit = 50)
    {
        $r = self::request('GET', '/messages/' . rawurlencode($sessionId) . '/load', ['limit' => $limit]);
        if (!$r['ok']) {
            return $r;
        }
        $list = is_array($r['data']) ? $r['data'] : [];
        $out  = [];
        foreach ($list as $m) {
            $out[] = [
                'id'      => isset($m['id']) ? $m['id'] : '',
                'role'    => isset($m['role']) ? $m['role'] : 'user',
                'content' => isset($m['content']) ? $m['content'] : '',
                'created_at' => isset($m['created_at']) ? $m['created_at'] : '',
            ];
        }
        // 服务端按时间倒序游标翻页，这里恢复为时间正序便于前端渲染
        return ['ok' => true, 'msg' => 'ok', 'data' => array_reverse($out)];
    }

    /**
     * 知识库问答（SSE 流式），逐事件回调
     *
     * $onEvent 收到 5 个参数：($responseType, $content, $done, $payload, $rawEvent)
     *
     * @param string   $sessionId
     * @param string   $query
     * @param array    $kbIds
     * @param callable $onEvent
     * @param array    $extra   额外请求体字段
     * @return array ['ok'=>bool,'msg'=>string]
     */
    public static function knowledgeChatStream($sessionId, $query, $kbIds, $onEvent, $extra = [])
    {
        $c = self::conf();

        $body = [
            'query'              => $query,
            'knowledge_base_ids' => array_values($kbIds),
        ];
        foreach ($extra as $k => $v) {
            if ($v !== null) {
                $body[$k] = $v;
            }
        }

        $buffer   = '';
        $finished = false;

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, self::url('/knowledge-chat/' . rawurlencode($sessionId)));
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'X-API-Key: ' . $c['api_key'],
            'Content-Type: application/json',
            'Accept: text/event-stream',
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, isset($c['chat_timeout']) ? (int) $c['chat_timeout'] : 300);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

        // 关键：关闭缓冲，逐块回调，前端才能实时看到增量
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $chunk) use (&$buffer, &$finished, $onEvent) {
            $buffer .= $chunk;

            // SSE 以空行分隔事件
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block  = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);

                $dataLines = [];
                foreach (preg_split("/\r?\n/", $block) as $line) {
                    if (strpos($line, 'data:') === 0) {
                        $dataLines[] = ltrim(substr($line, 5));
                    }
                }
                if (!$dataLines) {
                    continue;
                }

                $json = json_decode(implode("\n", $dataLines), true);
                if (!is_array($json)) {
                    continue;
                }

                $type    = isset($json['response_type']) ? $json['response_type'] : '';
                $content = isset($json['content']) ? $json['content'] : '';
                $done    = !empty($json['done']);

                try {
                    call_user_func($onEvent, $type, $content, $done, $json, $block);
                } catch (\Exception $e) {
                    // 前端断开等异常不应中断服务端会话
                }

                if ($type === 'complete' || $type === 'error') {
                    $finished = true;
                }
            }
            return strlen($chunk);
        });

        $ok  = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($ok === false) {
            return ['ok' => false, 'msg' => 'WeKnora 流式连接失败：' . $err];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'msg' => 'WeKnora 对话失败（HTTP ' . $code . '）'];
        }
        return ['ok' => true, 'msg' => $finished ? 'ok' : 'stream ended'];
    }

    // ========================================================================
    // Wiki
    // ========================================================================

    /**
     * 单库 Wiki 页面搜索
     *
     * @param string $kbId
     * @param string $query
     * @param int    $limit
     * @return array
     */
    public static function wikiSearch($kbId, $query, $limit = 20)
    {
        $path = '/knowledgebase/' . rawurlencode($kbId) . '/wiki/search';
        $r = self::request('GET', $path, ['q' => $query, 'limit' => $limit]);
        if (!$r['ok']) {
            return $r;
        }
        // 该接口返回 {"pages":[...]}，未带 data 包装
        $pages = [];
        if (isset($r['meta']['pages'])) {
            $pages = $r['meta']['pages'];
        } elseif (isset($r['data']['pages'])) {
            $pages = $r['data']['pages'];
        } elseif (is_array($r['data']) && isset($r['data'][0])) {
            $pages = $r['data'];
        }
        return ['ok' => true, 'msg' => 'ok', 'data' => self::normalizeWikiPages($pages)];
    }

    /**
     * Wiki 页面列表
     *
     * @param string $kbId
     * @param array  $params
     * @return array
     */
    public static function wikiPages($kbId, $params = [])
    {
        $q = [
            'page'      => isset($params['page']) ? (int) $params['page'] : 1,
            'page_size' => isset($params['page_size']) ? (int) $params['page_size'] : 20,
        ];
        foreach (['query', 'page_type', 'status', 'category_path', 'folder_id', 'sort_by', 'sort_order'] as $k) {
            if (isset($params[$k]) && $params[$k] !== '') {
                $q[$k] = $params[$k];
            }
        }

        $r = self::request('GET', '/knowledgebase/' . rawurlencode($kbId) . '/wiki/pages', $q);
        if (!$r['ok']) {
            return $r;
        }
        $d = $r['data'];
        $pages = [];
        $total = 0;
        if (is_array($d)) {
            if (isset($d['pages']) && is_array($d['pages'])) {
                $pages = $d['pages'];
                $total = isset($d['total']) ? (int) $d['total'] : count($pages);
            } elseif (isset($d[0])) {
                $pages = $d;
                $total = count($d);
            }
        }
        return ['ok' => true, 'msg' => 'ok', 'data' => [
            'list'  => self::normalizeWikiPages($pages),
            'total' => $total,
        ]];
    }

    /**
     * Wiki 索引（按类型分组）
     *
     * @param string $kbId
     * @param int    $limit
     * @return array
     */
    public static function wikiIndex($kbId, $limit = 50)
    {
        $r = self::request('GET', '/knowledgebase/' . rawurlencode($kbId) . '/wiki/index', ['limit' => $limit]);
        if (!$r['ok']) {
            return $r;
        }
        return ['ok' => true, 'msg' => 'ok', 'data' => $r['data']];
    }

    /**
     * Wiki 统计
     *
     * @param string $kbId
     * @return array
     */
    public static function wikiStats($kbId)
    {
        return self::request('GET', '/knowledgebase/' . rawurlencode($kbId) . '/wiki/stats');
    }

    /**
     * 获取单个 Wiki 页面详情
     *
     * @param string $kbId
     * @param string $slug
     * @return array
     */
    public static function wikiPage($kbId, $slug)
    {
        // slug 是通配路径（如 concept/example），逐段编码但保留 /
        $segments = array_map('rawurlencode', explode('/', trim($slug, '/')));
        $path = '/knowledgebase/' . rawurlencode($kbId) . '/wiki/pages/' . implode('/', $segments);
        $r = self::request('GET', $path);
        if (!$r['ok']) {
            return $r;
        }
        return ['ok' => true, 'msg' => 'ok', 'data' => self::normalizeWikiPage($r['data'])];
    }

    /**
     * wiki 页面结构归一化
     *
     * @param array $pages
     * @return array
     */
    private static function normalizeWikiPages($pages)
    {
        if (!is_array($pages)) {
            return [];
        }
        $out = [];
        foreach ($pages as $p) {
            if (!is_array($p)) {
                continue;
            }
            $out[] = [
                'id'         => isset($p['id']) ? $p['id'] : '',
                'slug'       => isset($p['slug']) ? $p['slug'] : '',
                'title'      => isset($p['title']) ? $p['title'] : '',
                'page_type'  => isset($p['page_type']) ? $p['page_type'] : '',
                'summary'    => isset($p['summary']) ? $p['summary'] : '',
                'category_path' => isset($p['category_path']) ? $p['category_path'] : '',
                'updated_at' => isset($p['updated_at']) ? $p['updated_at'] : '',
                'match_snippet' => isset($p['match_snippet']) ? $p['match_snippet'] : '',
            ];
        }
        return $out;
    }

    /**
     * 单个 wiki 页面归一化
     *
     * @param array $p
     * @return array
     */
    private static function normalizeWikiPage($p)
    {
        if (!is_array($p)) {
            return [];
        }
        return [
            'id'           => isset($p['id']) ? $p['id'] : '',
            'slug'         => isset($p['slug']) ? $p['slug'] : '',
            'title'        => isset($p['title']) ? $p['title'] : '',
            'page_type'    => isset($p['page_type']) ? $p['page_type'] : '',
            'summary'      => isset($p['summary']) ? $p['summary'] : '',
            'content'      => isset($p['content']) ? $p['content'] : '',
            'aliases'      => isset($p['aliases']) ? $p['aliases'] : [],
            'out_links'    => isset($p['out_links']) ? $p['out_links'] : [],
            'in_link_titles' => isset($p['in_link_titles']) ? $p['in_link_titles'] : [],
            'source_refs'  => isset($p['source_refs']) ? $p['source_refs'] : [],
            'category_path' => isset($p['category_path']) ? $p['category_path'] : '',
            'version'      => isset($p['version']) ? $p['version'] : 1,
            'updated_at'   => isset($p['updated_at']) ? $p['updated_at'] : '',
        ];
    }
}
