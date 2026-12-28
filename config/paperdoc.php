<?php

return [

    /*
    |--------------------------------------------------------------------------
    | OCR Settings
    |--------------------------------------------------------------------------
    |
    | Configuration for Optical Character Recognition on scanned documents.
    |
    | - enabled: true = always run OCR, false = never, 'auto' = auto-detect
    |   (only sections made of pictures with at most 60 characters of text, such
    |   as a page number, which the recognised text replaces; a section holding
    |   more text, a table, a list, a heading, a quotation or code is left alone)
    | - driver: the OCR engine to use (currently 'tesseract')
    | - min_text_ratio: auto-detection threshold — if the ratio of text elements
    |   to total elements is below this value, the page is considered scanned
    |
    */

    'ocr' => [
        'enabled'        => function_exists('env') ? env('PAPERDOC_OCR_ENABLED', 'auto') : 'auto',
        'driver'         => 'tesseract',
        'language'       => function_exists('env') ? env('PAPERDOC_OCR_LANGUAGE', 'auto') : 'auto',
        'min_text_ratio' => 0.1,

        // Parallel processing: number of concurrent OCR processes
        // 'auto' = number of CPU cores, or set a fixed integer
        'pool_size'       => function_exists('env') ? env('PAPERDOC_OCR_POOL_SIZE', 'auto') : 'auto',

        // Seconds a recognition may take, 0 for no limit
        'process_timeout' => function_exists('env') ? (int) env('PAPERDOC_OCR_TIMEOUT', 60) : 60,

        'tesseract' => [
            'binary'  => function_exists('env') ? env('TESSERACT_PATH', 'tesseract') : 'tesseract',
            'options' => ['--psm 1', '--oem 3'],
        ],

        /*
        |----------------------------------------------------------------------
        | Post-Processing Pipeline
        |----------------------------------------------------------------------
        |
        | Multi-layer pipeline applied after noise filtering, before LLM.
        |
        | Layer 1 (char_substitution): OCR confusions the context gives away (W0RLD → WORLD,
        |                              2O24 → 2024); rn → m only with the layer 2 dictionary
        | Layer 2 (spell_correction):  Levenshtein + dictionary
        | Layer 3 (ngram):             Bigram/trigram language model
        | Layer 4 (patterns):          Date, phone, IBAN, amount recognition
        | Layer 5 (structure):         Heading/paragraph/list detection → Markdown
        |
        */

        'post_processing' => [
            'enabled' => true,

            'char_substitution' => true,

            // Layer 2 — requires a dictionary generated via:
            //   php artisan paperdoc:build-dictionary path/to/texts/
            'spell_correction' => [
                'enabled'         => function_exists('env') ? env('PAPERDOC_SPELL_ENABLED', false) : false,
                'dictionary'      => function_exists('env') ? env('PAPERDOC_SPELL_DICTIONARY') : null,
                'max_distance'    => 1,
                'min_word_length' => 5,
                'ignore'          => [],
            ],

            // Layer 3 — requires a model trained via:
            //   php artisan paperdoc:train-ngram path/to/texts/
            'ngram' => [
                'enabled'           => function_exists('env') ? env('PAPERDOC_NGRAM_ENABLED', false) : false,
                'model_path'        => function_exists('env') ? env('PAPERDOC_NGRAM_MODEL') : null,
                'min_score_ratio'   => 5.0,
                'max_edit_distance' => 1,
            ],

            'patterns' => true,

            'structure' => [
                'enabled'            => true,
                'max_heading_length' => 60,
                'emit_markdown'      => true,
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | LLM Augmentation Settings
    |--------------------------------------------------------------------------
    |
    | Configuration for LLM-based post-processing of OCR output.
    | Built-in HTTP providers — no third-party SDK required.
    |
    | Supported providers: openai, anthropic, gemini, ollama
    |
    */

    'llm' => [
        'enabled'  => function_exists('env') ? env('PAPERDOC_LLM_ENABLED', false) : false,
        'provider' => function_exists('env') ? env('PAPERDOC_LLM_PROVIDER', 'openai') : 'openai',
        'model'    => function_exists('env') ? env('PAPERDOC_LLM_MODEL', 'gpt-4o-mini') : 'gpt-4o-mini',
        'api_key'  => function_exists('env') ? env('PAPERDOC_LLM_API_KEY') : null,
        'base_url' => function_exists('env') ? env('PAPERDOC_LLM_BASE_URL') : null,

        'options' => [
            'temperature' => 0.1,
            'max_tokens'  => 4096,
        ],
    ],

];
