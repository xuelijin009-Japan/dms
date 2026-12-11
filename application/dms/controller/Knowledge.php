<?php
namespace app\dms\controller;

use think\Request;
use think\Db;

/**
 * 知识库控制器
 * Class Knowledge
 * @package app\dms\controller
 */
class Knowledge extends Base
{
    /**
     * 回答中心（AI 问答）
     */
    public function answer()
    {
        return $this->fetch('knowledge/answer');
    }

    /**
     * 知识检索
     */
    public function search()
    {
        return $this->fetch('knowledge/search');
    }

    /**
     * 知识图谱
     */
    public function graph()
    {
        return $this->fetch('knowledge/graph');
    }

    /**
     * 知识库管理
     */
    public function manage()
    {
        return $this->fetch('knowledge/manage');
    }

    /**
     * 热门问题
     */
    public function hot()
    {
        return $this->fetch('knowledge/hot');
    }

    /**
     * 我的收藏
     */
    public function favorites()
    {
        return $this->fetch('knowledge/favorites');
    }

    // ========================================================================
    // AI 问答
    // ========================================================================

    /**
     * AI 问答（调用 DeepSeek）
     * POST /dms/knowledge/ask { question, history }
     * @param Request $request
     * @return \think\response\Json
     */
    public function ask(Request $request)
    {
        $question = $request->param('question', '', 'trim');
        $history  = $request->param('history', [], '');

        if (empty($question)) {
            return json(['code' => 400, 'msg' => '请输入问题']);
        }

        // 构建消息列表
        $systemPrompt = '你是一个专业的制药企业知识库助手，精通 GMP、质量管理、药品生产、仓储物流、文件管理等领域。请用专业、准确、简洁的中文回答问题。回答可以使用 Markdown 格式，包括标题、列表、表格、代码块等。';

        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
        ];

        // 附加上下文历史（最近 6 轮）
        if (is_array($history)) {
            $history = array_slice($history, -12);
            foreach ($history as $msg) {
                if (isset($msg['role'], $msg['content']) && in_array($msg['role'], ['user', 'assistant'])) {
                    $messages[] = ['role' => $msg['role'], 'content' => $msg['content']];
                }
            }
        }

        $messages[] = ['role' => 'user', 'content' => $question];

        $result = $this->callDeepSeek($messages);
        if (isset($result['error'])) {
            return json(['code' => 500, 'msg' => 'AI 调用失败：' . $result['error']]);
        }

        $answer = $result['answer'];

        // 保存问答记录
        $recordId = 0;
        try {
            $recordId = Db::name('kb_qa_record')->insertGetId([
                'question'    => $question,
                'answer'      => $answer,
                'user_id'     => $this->getUserId(),
                'username'    => $this->getRealname(),
                'is_favorite' => 0,
                'view_count'  => 0,
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Exception $e) {
            \think\Log::warning('[Knowledge ask] 保存问答记录失败: ' . $e->getMessage());
        }

        return json([
            'code' => 200,
            'msg'  => 'success',
            'data' => [
                'id'       => $recordId,
                'question' => $question,
                'answer'   => $answer,
            ],
        ]);
    }

    /**
     * 获取当前用户的问答历史
     * GET /dms/knowledge/getHistory
     */
    public function getHistory()
    {
        $userId = $this->getUserId();
        $list = Db::name('kb_qa_record')
            ->where('user_id', $userId)
            ->order('id desc')
            ->limit(50)
            ->select();
        return json(['code' => 200, 'msg' => 'success', 'data' => $list ?: []]);
    }

    /**
     * 清空当前用户的问答历史
     * POST /dms/knowledge/clearHistory
     */
    public function clearHistory()
    {
        $userId = $this->getUserId();
        Db::name('kb_qa_record')->where('user_id', $userId)->delete();
        return json(['code' => 200, 'msg' => '已清空']);
    }

    /**
     * 热门问题
     * GET /dms/knowledge/getHot
     */
    public function getHot()
    {
        // 按问题去重聚合，取出现次数最多的问题
        $rows = Db::query(
            "SELECT question, COUNT(*) AS ask_count, MAX(id) AS id
             FROM els_kb_qa_record
             WHERE question <> ''
             GROUP BY question
             ORDER BY ask_count DESC, id DESC
             LIMIT 20"
        );
        return json(['code' => 200, 'msg' => 'success', 'data' => $rows ?: []]);
    }

    /**
     * 收藏 / 取消收藏
     * POST /dms/knowledge/toggleFavorite { id }
     */
    public function toggleFavorite(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        $record = Db::name('kb_qa_record')->where('id', $id)->find();
        if (!$record) {
            return json(['code' => 404, 'msg' => '记录不存在']);
        }
        $newVal = $record['is_favorite'] ? 0 : 1;
        Db::name('kb_qa_record')->where('id', $id)->update(['is_favorite' => $newVal]);
        return json(['code' => 200, 'msg' => 'success', 'data' => ['is_favorite' => $newVal]]);
    }

    /**
     * 我的收藏
     * GET /dms/knowledge/getFavorites
     */
    public function getFavorites()
    {
        $userId = $this->getUserId();
        $list = Db::name('kb_qa_record')
            ->where('user_id', $userId)
            ->where('is_favorite', 1)
            ->order('id desc')
            ->select();
        return json(['code' => 200, 'msg' => 'success', 'data' => $list ?: []]);
    }

    // ========================================================================
    // 知识库文档管理 / 检索
    // ========================================================================

    /**
     * 知识库文档列表
     * GET /dms/knowledge/getDocuments?keyword=&category=
     */
    public function getDocuments(Request $request)
    {
        $keyword  = $request->param('keyword', '', 'trim');
        $category = $request->param('category', '', 'trim');

        $query = Db::name('kb_document');
        if ($keyword) {
            $query->where('title|content|tags', 'like', '%' . $keyword . '%');
        }
        if ($category) {
            $query->where('category', $category);
        }
        $list = $query->order('id desc')->select();
        return json(['code' => 200, 'msg' => 'success', 'data' => $list ?: []]);
    }

    /**
     * 新增 / 编辑知识库文档
     * POST /dms/knowledge/saveDocument { id?, title, content, category, tags }
     */
    public function saveDocument(Request $request)
    {
        $id       = $request->param('id', 0, 'intval');
        $title    = $request->param('title', '', 'trim');
        $content  = $request->param('content', '', '');
        $category = $request->param('category', '', 'trim');
        $tags     = $request->param('tags', '', 'trim');

        if (empty($title)) {
            return json(['code' => 400, 'msg' => '请输入标题']);
        }

        $data = [
            'title'           => $title,
            'content'         => $content,
            'category'        => $category,
            'tags'            => $tags,
        ];

        if ($id > 0) {
            Db::name('kb_document')->where('id', $id)->update($data);
        } else {
            $data['create_user_id']   = $this->getUserId();
            $data['create_username']  = $this->getRealname();
            $data['create_time']      = date('Y-m-d H:i:s');
            $id = Db::name('kb_document')->insertGetId($data);
        }

        return json(['code' => 200, 'msg' => '保存成功', 'data' => ['id' => $id]]);
    }

    /**
     * 删除知识库文档
     * POST /dms/knowledge/deleteDocument { id }
     */
    public function deleteDocument(Request $request)
    {
        $id = $request->param('id', 0, 'intval');
        if ($id <= 0) {
            return json(['code' => 400, 'msg' => '参数错误']);
        }
        Db::name('kb_document')->where('id', $id)->delete();
        return json(['code' => 200, 'msg' => '删除成功']);
    }

    /**
     * 知识检索（按关键词检索文档，返回匹配片段）
     * GET /dms/knowledge/searchDocuments?keyword=
     */
    public function searchDocuments(Request $request)
    {
        $keyword = $request->param('keyword', '', 'trim');
        if (empty($keyword)) {
            return json(['code' => 400, 'msg' => '请输入检索关键词']);
        }

        $list = Db::name('kb_document')
            ->where('title|content|tags', 'like', '%' . $keyword . '%')
            ->order('id desc')
            ->select();

        // 提取匹配片段
        foreach ($list as &$doc) {
            $doc['snippet'] = $this->makeSnippet($doc['content'], $keyword);
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => $list ?: []]);
    }

    /**
     * 知识图谱数据（分类 → 文档）
     * GET /dms/knowledge/getGraph
     */
    public function getGraph()
    {
        $docs = Db::name('kb_document')->field('id, title, category, tags')->select();

        $nodes = [];
        $edges = [];
        $catSet = [];

        foreach ($docs as $d) {
            $cat = $d['category'] ?: '未分类';
            if (!isset($catSet[$cat])) {
                $catSet[$cat] = true;
                $nodes[] = ['id' => 'cat_' . md5($cat), 'label' => $cat, 'type' => 'category'];
            }
            $nodes[] = ['id' => 'doc_' . $d['id'], 'label' => $d['title'], 'type' => 'document'];
            $edges[] = ['source' => 'cat_' . md5($cat), 'target' => 'doc_' . $d['id']];
        }

        return json(['code' => 200, 'msg' => 'success', 'data' => ['nodes' => $nodes, 'edges' => $edges]]);
    }

    // ========================================================================
    // 私有方法
    // ========================================================================

    /**
     * 调用 DeepSeek API
     * @param array $messages 消息列表
     * @return array ['answer' => string] 或 ['error' => string]
     */
    private function callDeepSeek($messages)
    {
        $apiKey  = config('deepseek.api_key');
        $baseUrl = config('deepseek.base_url');
        if (empty($apiKey) || empty($baseUrl)) {
            return ['error' => 'DeepSeek API 未配置'];
        }

        $postData = [
            'model'       => 'deepseek-chat',
            'messages'    => $messages,
            'temperature' => 0.7,
            'max_tokens'  => 4096,
            'stream'      => false,
        ];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $baseUrl . '/chat/completions',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($postData, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_TIMEOUT        => 120,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch);
        curl_close($ch);

        if ($error) {
            return ['error' => '网络请求失败：' . $error];
        }
        if ($httpCode !== 200) {
            $errorData = json_decode($response, true);
            $errorMsg  = isset($errorData['error']['message']) ? $errorData['error']['message'] : 'HTTP ' . $httpCode;
            return ['error' => $errorMsg];
        }

        $result = json_decode($response, true);
        if (!$result || !isset($result['choices'][0]['message']['content'])) {
            return ['error' => 'AI 返回格式异常'];
        }

        return ['answer' => $result['choices'][0]['message']['content']];
    }

    /**
     * 生成检索命中片段
     */
    private function makeSnippet($content, $keyword, $length = 120)
    {
        $text = strip_tags($content);
        $pos  = mb_stripos($text, $keyword);
        if ($pos === false) {
            return mb_substr($text, 0, $length);
        }
        $start = max(0, $pos - 40);
        return ($start > 0 ? '…' : '') . mb_substr($text, $start, $length) . '…';
    }
}
