<?php

return [
    // 로컬 AI(Ollama) 주소와 모델. 비워 두면 정해진 명령만 알아듣는다.
    'ollama_url' => rtrim((string) env('ANALYST_OLLAMA_URL', ''), '/'),
    'model' => env('ANALYST_MODEL', 'qwen3.5:4b'),
    'timeout' => (int) env('ANALYST_TIMEOUT', 90),
    // 관계도에 한 번에 그리는 인물 수
    'max_nodes' => 150,
];
