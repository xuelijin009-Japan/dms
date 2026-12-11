<?php
namespace app\dms\service;

use think\Db;
use app\dms\model\GxpDocumentModel;

/**
 * GxP 生效文档 → WeKnora GMP 知识库 同步服务
 *
 * 口径（与「GxP文档」页面完全一致）：
 *   直接复用 GxpDocumentModel::getEffectiveList()，即
 *   status='effective' AND delete_time IS NULL，并排除已废止、到期待复审的文档。
 *
 * 同步内容：
 *   每份生效文档以其「正文文件」（work_file_path）+ 未删除的「附件」一并上传，
 *   在 WeKnora 中以「<folder_prefix>/<文档编码>/」目录归类，
 *   文档标题携带编码、名称、版本、分类与生效日期，便于检索时溯源。
 *
 * 幂等：以本地 sync 记录表（els_dms_weknora_sync）+ 文件 sha1 判断是否需要重新上传，
 *       内容未变化时跳过，避免重复入库。
 */
class GxpDocumentSyncService
{
    /** 同步映射记录表 */
    const TABLE = 'els_dms_weknora_sync';

    /** 允许同步的文件扩展名（WeKnora docreader 支持的常见类型） */
    private static $allowExt = ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt', 'md', 'txt', 'html', 'htm', 'csv'];

    /**
     * 获取 GxP 生效文档全量列表（不分页）
     *
     * @return array
     */
    public static function getEffectiveDocs()
    {
        $model = new GxpDocumentModel();
        $first = $model->getEffectiveList([], 1, 1);
        $total = isset($first['total']) ? (int) $first['total'] : 0;
        if ($total <= 0) {
            return [];
        }
        $res = $model->getEffectiveList([], 1, $total);
        return isset($res['list']) ? $res['list'] : [];
    }

    /**
     * 解析文档的物理文件（正文 + 附件）
     *
     * @param array $doc 文档行
     * @return array [['path'=>绝对路径,'name'=>知识库内文件名,'kind'=>'main|attachment','hash'=>sha1], ...]
     */
    public static function resolveDocFiles($doc)
    {
        $publicRoot = rtrim((defined('ROOT_PATH') ? ROOT_PATH : dirname(dirname(dirname(__DIR__))) . '/'), '/\\') . '/public';
        $files = [];

        // 1) 正文文件
        $mainPath = isset($doc['work_file_path']) ? trim((string) $doc['work_file_path']) : '';
        if ($mainPath !== '') {
            $abs = $publicRoot . '/' . ltrim(str_replace('\\', '/', $mainPath), '/');
            if (is_file($abs)) {
                $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
                if (in_array($ext, self::$allowExt, true)) {
                    $baseName = self::safeFileName(
                        (isset($doc['doc_code']) ? $doc['doc_code'] : 'DOC') . '_' .
                        (isset($doc['doc_name']) ? $doc['doc_name'] : 'document')
                    );
                    $files[] = [
                        'path' => $abs,
                        'name' => $baseName . ($ext ? '.' . $ext : ''),
                        'kind' => 'main',
                        'hash' => sha1_file($abs),
                        'size' => filesize($abs),
                    ];
                }
            }
        }

        // 2) 附件（未删除）
        $docId = isset($doc['id']) ? (int) $doc['id'] : 0;
        if ($docId > 0) {
            try {
                $atts = Db::table('els_dms_doc_draft_attachment')
                    ->where('draft_id', $docId)
                    ->whereNull('delete_time')
                    ->order('sort_order', 'asc')
                    ->select();
            } catch (\Exception $e) {
                $atts = [];
            }
            foreach ($atts as $a) {
                $rel = isset($a['file_path']) ? trim((string) $a['file_path']) : '';
                if ($rel === '') {
                    continue;
                }
                $abs = $publicRoot . '/' . ltrim(str_replace('\\', '/', $rel), '/');
                if (!is_file($abs)) {
                    continue;
                }
                $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
                if (!in_array($ext, self::$allowExt, true)) {
                    continue;
                }
                $name = isset($a['original_filename']) && $a['original_filename'] !== ''
                    ? $a['original_filename']
                    : basename($abs);
                $name = self::safeFileName(pathinfo($name, PATHINFO_FILENAME));
                $files[] = [
                    'path' => $abs,
                    'name' => '附件_' . $name . ($ext ? '.' . $ext : ''),
                    'kind' => 'attachment',
                    'hash' => sha1_file($abs),
                    'size' => filesize($abs),
                ];
            }
        }

        return $files;
    }

    /**
     * 文件名安全化（去掉 WeKnora / 文件系统不接受的字符）
     *
     * @param string $name
     * @return string
     */
    private static function safeFileName($name)
    {
        $name = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], '_', (string) $name);
        $name = preg_replace('/\s+/u', ' ', $name);
        $name = trim($name);
        if ($name === '') {
            $name = 'document';
        }
        return mb_substr($name, 0, 80);
    }

    /**
     * 同步状态总览（不联网）
     *
     * @return array
     */
    public static function getSyncOverview()
    {
        $docs = self::getEffectiveDocs();
        $records = self::loadAllRecords();

        $items = [];
        foreach ($docs as $doc) {
            $docId = (int) $doc['id'];
            $files = self::resolveDocFiles($doc);
            $rec = isset($records[$docId]) ? $records[$docId] : null;

            $items[] = [
                'doc_id'      => $docId,
                'doc_code'    => isset($doc['doc_code']) ? $doc['doc_code'] : '',
                'doc_name'    => isset($doc['doc_name']) ? $doc['doc_name'] : '',
                'doc_version' => isset($doc['doc_version']) ? $doc['doc_version'] : '',
                'category'    => isset($doc['category_name']) ? $doc['category_name'] : '',
                'effective_date' => isset($doc['expected_effect_date']) ? $doc['expected_effect_date'] : '',
                'file_count'  => count($files),
                'total_size'  => array_sum(array_column($files, 'size')),
                'files'       => array_map(function ($f) {
                    return ['name' => $f['name'], 'kind' => $f['kind'], 'size' => $f['size']];
                }, $files),
                'synced'      => !empty($rec),
                'synced_at'   => $rec ? $rec['sync_time'] : '',
                'weknora_ids' => $rec ? json_decode($rec['knowledge_ids'], true) : [],
                'status'      => $rec ? $rec['status'] : 'pending',
                'message'     => $rec ? $rec['message'] : '',
            ];
        }

        $synced = 0;
        foreach ($items as $it) {
            if ($it['status'] === 'success') {
                $synced++;
            }
        }

        return [
            'total'       => count($items),
            'synced'      => $synced,
            'pending'     => count($items) - $synced,
            'items'       => $items,
        ];
    }

    /**
     * 读取全部同步记录（doc_id => row）
     *
     * @return array
     */
    private static function loadAllRecords()
    {
        try {
            $rows = Db::table(self::TABLE)->select();
        } catch (\Exception $e) {
            return [];
        }
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['doc_id']] = $r;
        }
        return $map;
    }

    /**
     * 执行同步
     *
     * @param array $opts force=是否强制重传；limit=本次最多同步的文档数；doc_ids=指定文档
     * @return array 同步结果
     */
    public static function syncAll($opts = [])
    {
        $force   = !empty($opts['force']);
        $limit   = isset($opts['limit']) ? (int) $opts['limit'] : 0;
        $docIds  = isset($opts['doc_ids']) && is_array($opts['doc_ids']) ? array_map('intval', $opts['doc_ids']) : [];

        // 1) 解析目标知识库
        $kb = WeKnoraService::resolveGmpKb();
        if (!$kb['ok']) {
            return ['ok' => false, 'msg' => $kb['msg'], 'data' => null];
        }
        $kbId = $kb['data']['id'];

        $conf   = WeKnoraService::conf();
        $prefix = isset($conf['folder_prefix']) ? trim($conf['folder_prefix'], '/') : 'GxP生效文档';

        // 2) 拉取生效文档
        $docs = self::getEffectiveDocs();
        if ($docIds) {
            $docs = array_values(array_filter($docs, function ($d) use ($docIds) {
                return in_array((int) $d['id'], $docIds, true);
            }));
        }

        $records = self::loadAllRecords();
        $result  = [
            'kb_id'    => $kbId,
            'kb_name'  => $kb['data']['name'],
            'total'    => count($docs),
            'synced'   => 0,
            'skipped'  => 0,
            'failed'   => 0,
            'details'  => [],
        ];

        $done = 0;
        foreach ($docs as $doc) {
            if ($limit > 0 && $done >= $limit) {
                break;
            }

            $docId = (int) $doc['id'];
            $files = self::resolveDocFiles($doc);
            if (!$files) {
                self::saveRecord($docId, $kbId, [], 'failed', '未找到可同步的正文或附件文件', '');
                $result['failed']++;
                $result['details'][] = [
                    'doc_id' => $docId,
                    'doc_code' => $doc['doc_code'],
                    'doc_name' => $doc['doc_name'],
                    'status' => 'failed',
                    'message' => '未找到可同步的正文或附件文件',
                ];
                $done++;
                continue;
            }

            // 内容指纹：文件哈希合集，用于增量判断
            $fingerprint = sha1(implode('|', array_map(function ($f) {
                return $f['name'] . ':' . $f['hash'];
            }, $files)));

            $rec = isset($records[$docId]) ? $records[$docId] : null;
            if (!$force && $rec && $rec['status'] === 'success' && isset($rec['fingerprint']) && $rec['fingerprint'] === $fingerprint) {
                $result['skipped']++;
                $result['details'][] = [
                    'doc_id' => $docId,
                    'doc_code' => $doc['doc_code'],
                    'doc_name' => $doc['doc_name'],
                    'status' => 'skipped',
                    'message' => '内容未变化，跳过',
                ];
                $done++;
                continue;
            }

            // 目录：GxP生效文档/<文档编码>-<文档名>
            $folder = $prefix . '/' . self::safeFileName(
                (isset($doc['doc_code']) ? $doc['doc_code'] : 'DOC') . '-' . (isset($doc['doc_name']) ? $doc['doc_name'] : 'document')
            );

            $metadata = [
                '来源系统'   => 'DMS 文档管理系统',
                '文档编码'   => isset($doc['doc_code']) ? $doc['doc_code'] : '',
                '文档名称'   => isset($doc['doc_name']) ? $doc['doc_name'] : '',
                '版本'       => isset($doc['doc_version']) ? $doc['doc_version'] : '',
                '文档分类'   => isset($doc['category_name']) ? $doc['category_name'] : '',
                '生效日期'   => isset($doc['expected_effect_date']) ? $doc['expected_effect_date'] : '',
                '起草人'     => isset($doc['drafter_name']) ? $doc['drafter_name'] : '',
                '文件性质'   => '生效版 GxP 文件',
                'DMS文档ID'  => (string) $docId,
            ];

            $ids     = [];
            $errors  = [];
            $uploaded = 0;

            foreach ($files as $f) {
                $remoteName = $folder . '/' . $f['name'];
                $up = WeKnoraService::uploadFile($kbId, $f['path'], $remoteName, $metadata);

                if ($up['ok']) {
                    $uploaded++;
                    if (isset($up['data']['id'])) {
                        $ids[] = $up['data']['id'];
                    }
                } elseif (!empty($up['duplicate'])) {
                    // 已存在：记录其 ID，视为成功
                    $uploaded++;
                    if (isset($up['data']['id'])) {
                        $ids[] = $up['data']['id'];
                    }
                } else {
                    $errors[] = $f['name'] . '：' . $up['msg'];
                }
            }

            if ($uploaded > 0 && !$errors) {
                self::saveRecord($docId, $kbId, $ids, 'success', '', $fingerprint);
                $result['synced']++;
                $status  = 'success';
                $message = '已同步 ' . $uploaded . ' 个文件到 ' . $folder;
            } elseif ($uploaded > 0 && $errors) {
                self::saveRecord($docId, $kbId, $ids, 'partial', implode('；', $errors), $fingerprint);
                $result['failed']++;
                $status  = 'partial';
                $message = '部分成功，失败：' . implode('；', $errors);
            } else {
                self::saveRecord($docId, $kbId, $ids, 'failed', implode('；', $errors), $fingerprint);
                $result['failed']++;
                $status  = 'failed';
                $message = '同步失败：' . implode('；', $errors);
            }

            $result['details'][] = [
                'doc_id'   => $docId,
                'doc_code' => $doc['doc_code'],
                'doc_name' => $doc['doc_name'],
                'status'   => $status,
                'message'  => $message,
            ];

            $done++;
        }

        return ['ok' => true, 'msg' => 'ok', 'data' => $result];
    }

    /**
     * 写入/更新同步记录
     *
     * @param int    $docId
     * @param string $kbId
     * @param array  $knowledgeIds
     * @param string $status
     * @param string $message
     * @param string $fingerprint
     * @return void
     */
    private static function saveRecord($docId, $kbId, $knowledgeIds, $status, $message, $fingerprint)
    {
        $now = date('Y-m-d H:i:s');
        $data = [
            'kb_id'         => $kbId,
            'knowledge_ids' => json_encode(array_values($knowledgeIds), JSON_UNESCAPED_UNICODE),
            'status'        => $status,
            'message'       => mb_substr((string) $message, 0, 900),
            'fingerprint'   => $fingerprint,
            'sync_time'     => $now,
            'update_time'   => $now,
        ];

        try {
            $exists = Db::table(self::TABLE)->where('doc_id', $docId)->find();
            if ($exists) {
                Db::table(self::TABLE)->where('doc_id', $docId)->update($data);
            } else {
                $data['doc_id']     = $docId;
                $data['create_time'] = $now;
                Db::table(self::TABLE)->insert($data);
            }
        } catch (\Exception $e) {
            // 记录表不可用时不影响主流程（下次仍按指纹重传）
        }
    }
}
