<?php
namespace Ai\Helpers;

/**
 * 工具调用（function calling）的格式归一
 *
 * 各家把同一件事写成了两套结构，业务层不该为此写两份代码：
 *
 *   Anthropic 系                        OpenAI 系
 *   ----------------------------------  ------------------------------------------
 *   工具定义   {name, description,       {type:'function', function:{name,
 *              input_schema}                description, parameters}}
 *   模型发起   content 块 {type:         message.tool_calls[] {id, type:'function',
 *              'tool_use', id, name,        function:{name, arguments:"JSON 字符串"}}
 *              input:数组}
 *   结果回填   user 消息里的 {type:      独立的 {role:'tool', tool_call_id, content}
 *              'tool_result',               消息，且必须紧跟在该 assistant 回合之后
 *              tool_use_id, content}
 *   结束原因   stop_reason:'tool_use'    finish_reason:'tool_calls'
 *
 * 本库对外统一采用 **Anthropic 风格**（结构更自洽：工具调用与文本同在 content 块里，
 * input 是数组而非字符串），由协议层在发出前转成目标平台的格式、在收到后转回来。
 * 用户也可以直接写 OpenAI 原生格式，这里会识别并原样放行，不强制迁移。
 */
class Tools
{
    /**
     * 是否为 OpenAI 原生的工具定义（{type:'function', function:{...}}）
     * @param array<string, mixed> $tool
     */
    public static function isOpenAiToolDef(array $tool): bool
    {
        return isset($tool['type'], $tool['function']) && $tool['type'] === 'function';
    }

    /**
     * 是否为平台的**服务端工具**（由平台自己执行，不回调业务代码）
     *
     * 联网搜索、代码执行这类工具，各家都是往 tools 里塞一个自带 type 的条目，
     * 且形态各不相同：
     *
     *   {type:'web_search_20250305', name:'web_search', max_uses:5}   Claude
     *   {type:'web_search', web_search:{enable:true}}                 智谱 GLM
     *   {type:'builtin_function', function:{name:'$web_search'}}      Kimi
     *   {type:'web_search', filters:{allowed_domains:[...]}}          xAI
     *
     * 它们的共同点是**带 type 且 type 不是 'function'**。识别出来后必须原样放行：
     * 这些结构不是「函数工具的另一种写法」，任何字段改写都会让平台认不出来。
     *
     * 注意判断顺序——Claude 的写法同时带 name，若先按 name 当统一格式处理，
     * 会被改写成 {type:'function', function:{name:'web_search_20250305'}}，
     * 平台收到的就是一个不存在的函数工具。
     *
     * @param array<string, mixed> $tool
     */
    public static function isServerToolDef(array $tool): bool
    {
        return isset($tool['type']) && is_string($tool['type']) && $tool['type'] !== 'function';
    }

    /**
     * 工具定义 → OpenAI 格式
     *
     * @param array<int, array<string, mixed>> $tools 统一格式或 OpenAI 原生格式的工具定义数组
     * @return array<int, array<string, mixed>> OpenAI 的 tools 数组
     */
    public static function toOpenAiDefs(array $tools): array
    {
        $out = [];
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            if (self::isOpenAiToolDef($tool)) {
                // 已经是目标格式，只把 JSON Schema 里的空对象修正回来
                if (isset($tool['function']['parameters']) && is_array($tool['function']['parameters'])) {
                    $tool['function']['parameters'] = self::normalizeSchema($tool['function']['parameters']);
                }
                $out[] = $tool;
                continue;
            }
            if (self::isServerToolDef($tool)) {
                $out[] = $tool;                       // 平台服务端工具，原样放行
                continue;
            }
            if (!isset($tool['name'])) {
                continue;
            }
            $schema = $tool['input_schema']
                ?? $tool['parameters']
                ?? ['type' => 'object', 'properties' => new \stdClass()];
            $out[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => (string) $tool['name'],
                    'description' => (string) ($tool['description'] ?? ''),
                    // OpenAI 叫 parameters，Anthropic 叫 input_schema，同为 JSON Schema
                    'parameters'  => self::normalizeSchema($schema),
                ],
            ];
        }
        return $out;
    }

    /**
     * 工具定义 → Anthropic 格式
     *
     * @param array<int, array<string, mixed>> $tools 统一格式或 OpenAI 原生格式的工具定义数组
     * @return array<int, array<string, mixed>> Anthropic 的 tools 数组
     */
    public static function toClaudeDefs(array $tools): array
    {
        $out = [];
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            if (self::isOpenAiToolDef($tool)) {
                $fn = $tool['function'];
                $out[] = [
                    'name'         => (string) ($fn['name'] ?? ''),
                    'description'  => (string) ($fn['description'] ?? ''),
                    'input_schema' => self::normalizeSchema(
                        $fn['parameters'] ?? ['type' => 'object', 'properties' => new \stdClass()]
                    ),
                ];
                continue;
            }
            if (self::isServerToolDef($tool)) {
                $out[] = $tool;                       // 平台服务端工具，原样放行
                continue;
            }
            if (isset($tool['name'])) {
                // 已经是目标格式，只把 JSON Schema 里的空对象修正回来
                if (isset($tool['input_schema']) && is_array($tool['input_schema'])) {
                    $tool['input_schema'] = self::normalizeSchema($tool['input_schema']);
                }
                $out[] = $tool;
            }
        }
        return $out;
    }

    /**
     * tool_choice → OpenAI 格式
     *
     * Anthropic: {type:'auto'|'any'|'tool', name?}
     * OpenAI:    'auto' | 'required' | 'none' | {type:'function', function:{name}}
     * @param mixed $choice
     * @return mixed
     */
    public static function toOpenAiToolChoice($choice)
    {
        if (is_string($choice)) {
            return $choice;
        }
        if (!is_array($choice) || !isset($choice['type'])) {
            return $choice;
        }
        switch ($choice['type']) {
            case 'auto':
                return 'auto';
            case 'any':
                return 'required';
            case 'none':
                return 'none';
            case 'tool':
                return isset($choice['name'])
                    ? ['type' => 'function', 'function' => ['name' => $choice['name']]]
                    : 'required';
            default:
                return $choice;
        }
    }

    /**
     * 消息数组 → OpenAI 格式
     *
     * 需要处理两处结构差异：
     *   1) assistant 的 content 块要拆成 content 文本 + tool_calls 数组
     *   2) user 里的 tool_result 块要拆成独立的 role:'tool' 消息，
     *      且必须紧跟在对应的 assistant 回合之后（OpenAI 会校验这个顺序）
     *
     * @param array<int, array<string, mixed>> $messages 统一格式（或已是 OpenAI 格式）的消息数组
     * @return array<int, array<string, mixed>> OpenAI 的 messages 数组
     */
    public static function toOpenAiMessages(array $messages): array
    {
        $out = [];
        foreach ($messages as $msg) {
            if (!is_array($msg) || !isset($msg['role'])) {
                continue;
            }
            $role    = $msg['role'];
            $content = $msg['content'] ?? '';

            // 已经是 OpenAI 原生写法：role:'tool' 或 assistant 带 tool_calls，原样放行
            if ($role === 'tool' || ($role === 'assistant' && isset($msg['tool_calls']))) {
                $out[] = $msg;
                continue;
            }
            // 纯字符串内容：无需转换
            if (!is_array($content)) {
                $out[] = $msg;
                continue;
            }

            if ($role === 'assistant') {
                $text      = '';
                $toolCalls = [];
                foreach ($content as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $type = $block['type'] ?? '';
                    if ($type === 'text') {
                        $text .= (string) ($block['text'] ?? '');
                    } elseif ($type === 'tool_use') {
                        $toolCalls[] = [
                            'id'       => (string) ($block['id'] ?? ''),
                            'type'     => 'function',
                            'function' => [
                                'name' => (string) ($block['name'] ?? ''),
                                // OpenAI 要求 arguments 是 JSON 字符串，不是对象
                                'arguments' => json_encode(
                                    $block['input'] ?? new \stdClass(),
                                    JSON_UNESCAPED_UNICODE
                                ),
                            ],
                        ];
                    }
                }
                $assistant = ['role' => 'assistant', 'content' => $text];
                if ($toolCalls) {
                    $assistant['tool_calls'] = $toolCalls;
                }
                $out[] = $assistant;
                continue;
            }

            // 媒体块要在这里翻译成 image_url：再往下就进 simplifyContent 了，
            // 那里只认 text，非 text 一律原样返回，agent_media 会带着内部格式
            // 直接飞到平台侧
            $content = MediaTranslator::translateContent($content, MediaTranslator::FAMILY_OPENAI);
            if (!is_array($content)) {
                $out[] = ['role' => $role, 'content' => $content];
                continue;
            }

            // user / system：拆出 tool_result，其余部分保留为普通消息
            $toolMsgs = [];
            $rest     = [];
            foreach ($content as $block) {
                if (is_array($block) && ($block['type'] ?? '') === 'tool_result') {
                    $toolMsgs[] = [
                        'role'         => 'tool',
                        'tool_call_id' => (string) ($block['tool_use_id'] ?? ''),
                        'content'      => self::flattenToolResult($block['content'] ?? ''),
                    ];
                } else {
                    $rest[] = $block;
                }
            }
            // tool 消息必须紧跟 assistant 回合，因此先于剩余内容写入
            foreach ($toolMsgs as $tm) {
                $out[] = $tm;
            }
            if ($rest) {
                $out[] = ['role' => $role, 'content' => self::simplifyContent($rest)];
            }
        }
        return $out;
    }

    /**
     * 消息数组 → Anthropic 格式
     *
     * 反向处理 OpenAI 原生写法：role:'tool' 合并回 user 的 tool_result 块，
     * assistant.tool_calls 合并回 content 的 tool_use 块。
     * 已是统一格式时原样返回。
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public static function toClaudeMessages(array $messages): array
    {
        $out = [];
        foreach ($messages as $msg) {
            if (!is_array($msg) || !isset($msg['role'])) {
                continue;
            }
            $role = $msg['role'];

            if ($role === 'tool') {
                $block = [
                    'type'        => 'tool_result',
                    'tool_use_id' => (string) ($msg['tool_call_id'] ?? ''),
                    'content'     => self::flattenToolResult($msg['content'] ?? ''),
                ];
                // 连续的 tool 消息合并进同一条 user 消息（Anthropic 要求如此）
                $last = count($out) - 1;
                if ($last >= 0 && $out[$last]['role'] === 'user' && is_array($out[$last]['content'])
                    && ($out[$last]['content'][0]['type'] ?? '') === 'tool_result') {
                    $out[$last]['content'][] = $block;
                } else {
                    $out[] = ['role' => 'user', 'content' => [$block]];
                }
                continue;
            }

            if ($role === 'assistant' && isset($msg['tool_calls']) && is_array($msg['tool_calls'])) {
                $blocks = [];
                $text   = (string) ($msg['content'] ?? '');
                if ($text !== '') {
                    $blocks[] = ['type' => 'text', 'text' => $text];
                }
                foreach ($msg['tool_calls'] as $tc) {
                    $fn   = $tc['function'] ?? [];
                    $args = $fn['arguments'] ?? '{}';
                    $blocks[] = [
                        'type'  => 'tool_use',
                        'id'    => (string) ($tc['id'] ?? ''),
                        'name'  => (string) ($fn['name'] ?? ''),
                        'input' => is_string($args) ? (json_decode($args, true) ?: []) : (array) $args,
                    ];
                }
                $out[] = ['role' => 'assistant', 'content' => $blocks];
                continue;
            }

            $out[] = $msg;
        }
        return $out;
    }

    /**
     * OpenAI 响应的 message → 统一格式的工具调用数组
     * @return array<int, array{id: string, name: string, input: array<string, mixed>}> [['id'=>..,'name'=>..,'input'=>array], ...]
     * @param array<string, mixed> $message
     */
    public static function fromOpenAiToolCalls(array $message): array
    {
        $calls = [];
        foreach (($message['tool_calls'] ?? []) as $tc) {
            if (!is_array($tc)) {
                continue;
            }
            $fn   = $tc['function'] ?? [];
            $args = $fn['arguments'] ?? '';
            $calls[] = [
                'id'    => (string) ($tc['id'] ?? ''),
                'name'  => (string) ($fn['name'] ?? ''),
                // arguments 是 JSON 字符串；模型偶尔会给出不合法 JSON，此时降级为空数组
                'input' => is_string($args) ? (json_decode($args, true) ?: []) : (array) $args,
            ];
        }
        return $calls;
    }

    /**
     * Anthropic 响应的 content 块数组 → 统一格式的工具调用数组
     * @return array<int, array{id: string, name: string, input: array<string, mixed>}> [['id'=>..,'name'=>..,'input'=>array], ...]
     * @param array<int, array<string, mixed>> $content
     */
    public static function fromClaudeContent(array $content): array
    {
        $calls = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'tool_use') {
                $calls[] = [
                    'id'    => (string) ($block['id'] ?? ''),
                    'name'  => (string) ($block['name'] ?? ''),
                    'input' => (array) ($block['input'] ?? []),
                ];
            }
        }
        return $calls;
    }

    /**
     * 结束原因归一
     *
     * 统一取值：end_turn（正常结束）、tool_use（要调工具）、max_tokens（长度截断）、
     * stop_sequence（命中停止词）、content_filter（被内容审核拦下）、refusal（模型拒答）
     * @param mixed $reason
     */
    public static function normalizeStopReason($reason): string
    {
        $r = strtolower(trim((string) $reason));
        $map = [
            // OpenAI 系
            'stop'           => 'end_turn',
            'tool_calls'     => 'tool_use',
            'function_call'  => 'tool_use',
            'length'         => 'max_tokens',
            'content_filter' => 'content_filter',
            // Anthropic 系（原样保留）
            'end_turn'       => 'end_turn',
            'tool_use'       => 'tool_use',
            'max_tokens'     => 'max_tokens',
            'stop_sequence'  => 'stop_sequence',
            'refusal'        => 'refusal',
            'pause_turn'     => 'pause_turn',
        ];
        return $map[$r] ?? $r;
    }

    /**
     * 修正 JSON Schema 里被 PHP 拍平的空对象
     *
     * `json_decode($json, true)` 会把 `{}` 和 `[]` 都变成 PHP 的 `[]`，原样 json_encode
     * 回去就写成了 `[]`。而 JSON Schema 规定 `properties`、`items`、`additionalProperties`
     * 以及各子 schema 位置必须是**对象**，DeepSeek / Kimi 这类严格校验的平台会直接 400：
     *
     *   Invalid schema for function 'CronList':
     *   at '/properties': [] is not of type "object"
     *
     * 这里递归把「必须为 schema 对象」的位置上的空数组换成 stdClass；`required`、`enum`、
     * `type`、工具列表这些真正的数组保持原样。
     *
     * @param mixed $schema
     * @return mixed
     */
    public static function normalizeSchema($schema)
    {
        if (!is_array($schema)) {
            return $schema;
        }
        if (!$schema) {
            // 空 schema 代表「任意」，编码成 {} 而不是 []
            return new \stdClass();
        }

        // bool 或 schema 型关键字
        foreach (['additionalProperties', 'additionalItems', 'unevaluatedProperties', 'unevaluatedItems'] as $k) {
            if (!array_key_exists($k, $schema)) {
                continue;
            }
            if (is_array($schema[$k])) {
                $schema[$k] = self::normalizeSchema($schema[$k]);
            }
        }

        // 值为 schema 的 map：空 map 必须是 {} 而不是 []
        foreach (['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'] as $k) {
            if (!isset($schema[$k]) || !is_array($schema[$k])) {
                continue;
            }
            if (!$schema[$k]) {
                $schema[$k] = new \stdClass();
                continue;
            }
            foreach ($schema[$k] as $name => $sub) {
                $schema[$k][$name] = self::normalizeSchema($sub);
            }
        }

        // dependencies（旧 draft）：属性依赖是字符串数组，schema 依赖才递归
        if (isset($schema['dependencies']) && is_array($schema['dependencies'])) {
            if (!$schema['dependencies']) {
                unset($schema['dependencies']);
            } elseif (!array_is_list($schema['dependencies'])) {
                foreach ($schema['dependencies'] as $name => $sub) {
                    $schema['dependencies'][$name] = self::normalizeSchema($sub);
                }
            }
        }

        // items：单个 schema 或 tuple 数组
        if (array_key_exists('items', $schema) && is_array($schema['items'])) {
            if (!$schema['items']) {
                $schema['items'] = new \stdClass();
            } elseif (array_is_list($schema['items'])) {
                foreach ($schema['items'] as $i => $sub) {
                    $schema['items'][$i] = self::normalizeSchema($sub);
                }
            } else {
                $schema['items'] = self::normalizeSchema($schema['items']);
            }
        }

        // 单 schema 型关键字
        foreach (['contains', 'propertyNames', 'not', 'if', 'then', 'else'] as $k) {
            if (isset($schema[$k]) && is_array($schema[$k])) {
                $schema[$k] = self::normalizeSchema($schema[$k]);
            }
        }

        // schema 列表：空列表不是合法 schema，删掉
        foreach (['oneOf', 'anyOf', 'allOf', 'prefixItems'] as $k) {
            if (!isset($schema[$k]) || !is_array($schema[$k])) {
                continue;
            }
            if (!$schema[$k]) {
                unset($schema[$k]);
                continue;
            }
            foreach ($schema[$k] as $i => $sub) {
                $schema[$k][$i] = self::normalizeSchema($sub);
            }
        }

        return $schema;
    }

    /**
     * 工具结果内容扁平化为字符串
     * Anthropic 允许 tool_result 的 content 是块数组，OpenAI 的 role:'tool' 只收字符串
     * @param mixed $content
     */
    protected static function flattenToolResult($content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return (string) $content;
        }
        $text = '';
        foreach ($content as $block) {
            if (is_string($block)) {
                $text .= $block;
            } elseif (is_array($block) && isset($block['text'])) {
                $text .= (string) $block['text'];
            }
        }
        // 结构化结果（如图片块）无法降级为纯文本时，原样序列化，避免丢信息
        if ($text !== '') {
            return $text;
        }
        $encoded = json_encode($content, JSON_UNESCAPED_UNICODE);
        return $encoded === false ? '' : $encoded;
    }

    /**
     * 只剩纯文本块时降级为字符串，否则保留数组（多模态附件仍需数组形式）
     * @param array<int, array<string, mixed>> $blocks
     * @return string|array<int, array<string, mixed>>
     */
    protected static function simplifyContent(array $blocks)
    {
        $text = '';
        foreach ($blocks as $b) {
            if (!is_array($b) || ($b['type'] ?? '') !== 'text') {
                return $blocks;
            }
            $text .= (string) ($b['text'] ?? '');
        }
        return $text;
    }
}
