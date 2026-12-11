<?php
namespace app\dms\controller;

use think\Request;
use app\dms\service\WeKnoraService;
use app\dms\service\GxpDocumentSyncService;

/**
 * WeKnora 知识库集成控制器
 *
 * 页面：
 *   chat  —— 知识库 > 智能对话
 *   wiki  —— 知识库 > Wiki
 *   sync  —— 知识库 > GxP文档同步
 *
 * 所有 WeKnora 调用均经由本控制器代理，API Key 不出服务端。
 *
 * Class Weknora
 * @package app\dms\controller
 */
class Weknora extends Base
{
    // ========================================================================
    // 页面
    // ========================================================================

    /**
     * 智能对话页面
     */
    public function chat()
    {
        $kb = WeKnoraService::resolveGmpKb();
        $this->assign([
            'kbId'       => $kb['ok'] ? $kb['data']['id'] : '',
            'kbName'     => $kb['ok'] ? $kb['data']['name'] : '',
            'configured' => WeKnoraService::isConfigured(),
        ]);
        return $this->fetch('knowledge/chat');
    }

    /**
     * Wiki 页面
     */
    public function wiki()
    {
        $kb = WeKnoraService::resolveGmpKb();
        $this->assign([
            'kbId'       => $kb['ok'] ? $kb['data']['id'] : '',
            'kbName'     => $kb['ok'] ? $kb['data']['name'] : '',
            'configured' => WeKnoraService::isConfigured(),
        ]);
        return $this->fetch('knowledge/wiki');
    }

    /**
     * 文档同步页面
     */
    public function sync()
    {
        $kb = WeKnoraService::resolveGmpKb();
        $this->assign([
            'kbId'       => $kb['ok'] ? $kb['data']['id'] : '',
            'kbName'     => $kb['ok'] ? $kb['data']['name'] : '',
            'configured' => WeKnoraService::isConfigured(),
        ]);
        return $this->fetch('knowledge/sync');
    }

    // ========================================================================
    // 配置与知识库
    // ========================================================================

    /**
     * 集成状态（知识库解析结果、可用能力）
     *
     * @return \think\response\Json
     */
    public function status()
    {
        if (!WeKnoraService::isConfigured()) {
            return json(['code' => 500, 'msg' => 'WeKnora 未配置 API Key', 'data' => null]);
        }

        $kb = WeKnoraService::resolveGmpKb(true);
        if (!$kb['ok']) {
            return json(['code' => 500, 'msg' => $kb['msg'], 'data' => null]);
        }

        $detail = WeKnoraService::getKnowledgeBase($kb['data']['id']);
        $info   = $detail['ok'] ? $detail['data'] : [];

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'configured'      => true,
                'kb_id'           => $kb['data']['id'],
                'kb_name'         => $kb['data']['name'],
                'description'     => isset($info['description']) ? $info['description'] : '',
                'knowledge_count' => isset($info['knowledge_count']) ? (int) $info['knowledge_count'] : 0,
                'chunk_count'     => isset($info['chunk_count']) ? (int) $info['chunk_count'] : 0,
                'capabilities'    => isset($info['capabilities']) ? $info['capabilities'] : [],
            ],
        ]);
    }

    /**
     * 知识库列表
     *
     * @return \think\response\Json
     */
    public function kbList()
    {
        $r = WeKnoraService::listKnowledgeBases();
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => []]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    // ========================================================================
    // 智能对话
    // ========================================================================

    /**
     * 创建会话
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function createSession(Request $request)
    {
        $title = $request->param('title', '新对话', 'trim');
        $r = WeKnoraService::createSession($title);
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => null]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => [
            'id'    => isset($r['data']['id']) ? $r['data']['id'] : '',
            'title' => isset($r['data']['title']) ? $r['data']['title'] : $title,
        ]]);
    }

    /**
     * 会话列表
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function sessionList(Request $request)
    {
        $page = $request->param('page', 1, 'intval');
        $r = WeKnoraService::listSessions($page > 0 ? $page : 1, 50);
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => ['list' => [], 'total' => 0]]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    /**
     * 删除会话
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function deleteSession(Request $request)
    {
        $id = $request->param('id', '', 'trim');
        if ($id === '') {
            return json(['code' => 400, 'msg' => '缺少会话 ID']);
        }
        $r = WeKnoraService::deleteSession($id);
        return $r['ok']
            ? json(['code' => 200, 'msg' => 'success'])
            : json(['code' => 500, 'msg' => $r['msg']]);
    }

    /**
     * 会话历史消息
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function messages(Request $request)
    {
        $id = $request->param('id', '', 'trim');
        if ($id === '') {
            return json(['code' => 400, 'msg' => '缺少会话 ID']);
        }
        $r = WeKnoraService::loadMessages($id, 60);
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => []]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    /**
     * 智能对话（SSE 流式输出）
     *
     * 前端用 fetch + ReadableStream 逐行读取本接口输出的 SSE，
     * 本方法把 WeKnora 的 StreamResponse 转换为简化的 SSE 事件。
     *
     * @param Request $request
     */
    public function chatStream(Request $request)
    {
        $sessionId = $request->param('session_id', '', 'trim');
        $query     = $request->param('query', '', 'trim');
        $kbId      = $request->param('kb_id', '', 'trim');

        // 关闭缓冲，保证增量实时到达浏览器
        @ini_set('zlib.output_compression', '0');
        @set_time_limit(0);
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }

        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        if ($sessionId === '' || $query === '') {
            $this->sse(['type' => 'error', 'msg' => '缺少会话 ID 或问题内容']);
            return;
        }

        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                $this->sse(['type' => 'error', 'msg' => $kb['msg']]);
                return;
            }
            $kbId = $kb['data']['id'];
        }

        // WeKnora 的 answer 事件 content 为增量片段，直接透传
        $sentLen = 0;

        $result = WeKnoraService::knowledgeChatStream(
            $sessionId,
            $query,
            [$kbId],
            function ($type, $content, $done, $json) use (&$sentLen) {
                switch ($type) {
                    case 'answer':
                        $delta = (string) $content;
                        if ($delta !== '') {
                            $sentLen += mb_strlen($delta, 'UTF-8');
                            $this->sse(['type' => 'answer', 'content' => $delta]);
                        }
                        break;

                    case 'thinking':
                        $this->sse(['type' => 'thinking', 'content' => (string) $content]);
                        break;

                    case 'references':
                        $refs = isset($json['knowledge_references']) ? $json['knowledge_references'] : [];
                        if ($refs) {
                            $this->sse(['type' => 'references', 'data' => WeKnoraService::normalizeRefs($refs)]);
                        }
                        break;

                    case 'session_title':
                        if ((string) $content !== '') {
                            $this->sse(['type' => 'title', 'title' => (string) $content]);
                        }
                        break;

                    case 'agent_query':
                        if (!empty($json['assistant_message_id'])) {
                            $this->sse(['type' => 'message_id', 'message_id' => $json['assistant_message_id']]);
                        }
                        break;

                    case 'error':
                        $msg = (string) $content;
                        if ($msg === '' && isset($json['data']['message'])) {
                            $msg = $json['data']['message'];
                        }
                        $this->sse(['type' => 'error', 'msg' => $msg ?: '生成失败']);
                        break;

                    case 'complete':
                        $this->sse(['type' => 'done']);
                        break;
                }
            }
        );

        if (!$result['ok']) {
            $this->sse(['type' => 'error', 'msg' => $result['msg']]);
        }
        $this->sse(['type' => 'end']);
    }

    /**
     * 输出一条 SSE 事件并立即 flush
     *
     * @param array $payload
     * @return void
     */
    private function sse($payload)
    {
        echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE) . "\n\n";
        @ob_flush();
        @flush();
    }

    /**
     * 知识检索（供对话页做“仅检索”）
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function search(Request $request)
    {
        $query = $request->param('query', '', 'trim');
        $kbId  = $request->param('kb_id', '', 'trim');
        $count = $request->param('match_count', 5, 'intval');

        if ($query === '') {
            return json(['code' => 400, 'msg' => '请输入检索内容']);
        }
        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                return json(['code' => 500, 'msg' => $kb['msg']]);
            }
            $kbId = $kb['data']['id'];
        }

        $r = WeKnoraService::knowledgeSearch($query, [$kbId], $count > 0 ? $count : 5);
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => []]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    // ========================================================================
    // Wiki
    // ========================================================================

    /**
     * Wiki 搜索 / 列表
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function wikiSearch(Request $request)
    {
        $kbId  = $request->param('kb_id', '', 'trim');
        $query = $request->param('q', '', 'trim');
        $mode  = $request->param('mode', 'search', 'trim');
        $page  = $request->param('page', 1, 'intval');
        $size  = $request->param('page_size', 20, 'intval');

        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                return json(['code' => 500, 'msg' => $kb['msg']]);
            }
            $kbId = $kb['data']['id'];
        }

        if ($mode === 'list' || $query === '') {
            $r = WeKnoraService::wikiPages($kbId, [
                'page'      => $page > 0 ? $page : 1,
                'page_size' => $size > 0 ? min($size, 100) : 20,
            ]);
        } else {
            $r = WeKnoraService::wikiSearch($kbId, $query, $size > 0 ? min($size, 100) : 20);
            if ($r['ok']) {
                $r['data'] = ['list' => $r['data'], 'total' => count($r['data'])];
            }
        }

        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => ['list' => [], 'total' => 0]]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    /**
     * Wiki 统计
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function wikiStats(Request $request)
    {
        $kbId = $request->param('kb_id', '', 'trim');
        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                return json(['code' => 500, 'msg' => $kb['msg']]);
            }
            $kbId = $kb['data']['id'];
        }
        $r = WeKnoraService::wikiStats($kbId);
        return $r['ok']
            ? json(['code' => 200, 'msg' => 'success', 'data' => $r['data']])
            : json(['code' => 500, 'msg' => $r['msg'], 'data' => new \stdClass()]);
    }

    /**
     * Wiki 页面详情
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function wikiPage(Request $request)
    {
        $kbId = $request->param('kb_id', '', 'trim');
        $slug = $request->param('slug', '', 'trim');

        if ($slug === '') {
            return json(['code' => 400, 'msg' => '缺少页面 slug']);
        }
        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                return json(['code' => 500, 'msg' => $kb['msg']]);
            }
            $kbId = $kb['data']['id'];
        }

        $r = WeKnoraService::wikiPage($kbId, $slug);
        return $r['ok']
            ? json(['code' => 200, 'msg' => 'success', 'data' => $r['data']])
            : json(['code' => 500, 'msg' => $r['msg'], 'data' => null]);
    }

    // ========================================================================
    // GxP 文档同步
    // ========================================================================

    /**
     * 同步状态总览
     *
     * @return \think\response\Json
     */
    public function syncOverview()
    {
        try {
            $data = GxpDocumentSyncService::getSyncOverview();
            return json(['code' => 200, 'msg' => 'success', 'data' => $data]);
        } catch (\Exception $e) {
            return json(['code' => 500, 'msg' => $e->getMessage(), 'data' => null]);
        }
    }

    /**
     * 执行同步
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function syncRun(Request $request)
    {
        set_time_limit(0);
        $force  = (bool) $request->param('force', 0, 'intval');
        $docIds = $request->param('doc_ids', '', 'trim');

        $opts = ['force' => $force];
        if ($docIds !== '') {
            $opts['doc_ids'] = array_map('intval', explode(',', $docIds));
        }

        try {
            $r = GxpDocumentSyncService::syncAll($opts);
        } catch (\Exception $e) {
            return json(['code' => 500, 'msg' => '同步异常：' . $e->getMessage(), 'data' => null]);
        }

        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => null]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }

    /**
     * 知识库内文档列表
     *
     * @param Request $request
     * @return \think\response\Json
     */
    public function knowledgeList(Request $request)
    {
        $kbId     = $request->param('kb_id', '', 'trim');
        $page     = $request->param('page', 1, 'intval');
        $pageSize = $request->param('page_size', 20, 'intval');
        $keyword  = $request->param('keyword', '', 'trim');
        $folder   = $request->param('folder_path', null);

        if ($kbId === '') {
            $kb = WeKnoraService::resolveGmpKb();
            if (!$kb['ok']) {
                return json(['code' => 500, 'msg' => $kb['msg']]);
            }
            $kbId = $kb['data']['id'];
        }

        $params = [
            'page'      => $page > 0 ? $page : 1,
            'page_size' => $pageSize > 0 ? min($pageSize, 100) : 20,
            'keyword'   => $keyword,
        ];
        if ($folder !== null) {
            $params['folder_path'] = $folder;
        }

        $r = WeKnoraService::listKnowledge($kbId, $params);
        if (!$r['ok']) {
            return json(['code' => 500, 'msg' => $r['msg'], 'data' => ['list' => [], 'total' => 0]]);
        }
        return json(['code' => 200, 'msg' => 'success', 'data' => $r['data']]);
    }
}
