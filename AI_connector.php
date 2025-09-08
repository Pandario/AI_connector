<?php
namespace Pandario\Handlers;
use Pandario\DbHelper;

class AIHandler {
    private $_db;

    public function __construct() {
        $this->_db = new DbHelper();
    }

    public function getSomethingById(int $id): ?array {
        $this->_db->setSQL("SELECT * FROM `something` WHERE `id` = ?");
        return $this->_db->getRow([$id]) ?: null;
    }

    public function PromptGenerate(int $someId): void {
        $row = $this->getSomethingById($someId);
        if (!$row) { return; }

        $jobJson = json_encode([
            'job' => [
                'id'           => (int)$row['id'],
                'title'        => (string)$row['title'],
                'place'        => (string)($row['place'] ?? ''),
                'date_opened'  => (string)$row['date_opened'],
                'date_closed'  => $row['date_closed'] ?: null,
                'requirements' => (string)($row['requirements'] ?? '')
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $instructions = <<<TXT
            Write /your text/. Use ONLY the provided JSON. Do not invent details.
            Output: /how you like/.

            Structure:
            - /ou, here you can add a lot/

            Style: No emojis.
        TXT;

        $apiKey = defined('OPENAI_API_KEY') ? OPENAI_API_KEY : '';
        if (!$apiKey) { error_log("OpenAI not configured"); return; }

        $input = $instructions . "\n\nJSON:\n" . $jobJson;

        $body = [
            'model'             => 'gpt-5-mini',
            'input'             => $input,
            'max_output_tokens' => 14000,
        ];

        $ch = curl_init('https://api.openai.com/v1/responses');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 120,
        ]);

        $resp = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($resp === false) {
            error_log('OpenAI request failed: ' . curl_error($ch));
            curl_close($ch);
            return;
        }
        curl_close($ch);

        $data = json_decode($resp, true);
        $textParts = [];
        /* Nope. It's not a mistake. Huge answers generated in chunks and sometimes data in first one empty  */
        if (!empty($data['output'])) {
            foreach ($data['output'] as $out) {
                if (isset($out['content'])) {
                    foreach ($out['content'] as $c) {
                        if (isset($c['text'])) {
                            $textParts[] = is_array($c['text'])
                                ? ($c['text']['value'] ?? '')
                                : $c['text'];
                        }
                    }
                }
            }
        }

        $text = trim(implode("\n", $textParts));
        if ($text === '') {
            error_log("OpenAI response contained no usable text: " . substr($resp, 0, 500));
            return;
        }
        
        $this->_db->setSQL("UPDATE `something` SET `prompt` = ? WHERE `id` = ?");
        $this->_db->updateRecord([$text, (int)$row['id']]);
    }

}

