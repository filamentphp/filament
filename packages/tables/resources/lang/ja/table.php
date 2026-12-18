<?php

declare(strict_types=1);

return [

    'column_manager' => [

        'heading' => 'カラム',

        'position' => ':count件中:position番目。',

        'position_in_group' => ':group内の:count件中:position番目。',

        'reordered' => ':columnを:count件中:position番目に移動しました。',

        'reordered_deferred' => ':columnを:count件中:position番目に移動しました。変更を保存するには列を適用してください。',

        'reordered_in_group' => ':columnを:group内の:count件中:position番目に移動しました。',

        'reordered_in_group_deferred' => ':columnを:group内の:count件中:position番目に移動しました。変更を保存するには列を適用してください。',

        'actions' => [

            'apply' => [
                'label' => 'カラムに適用',
            ],

            'move_up' => [
                'label' => ':columnを上に移動',
            ],

            'move_down' => [
                'label' => ':columnを下に移動',
            ],

            'reorder' => [
                'label' => 'カラムを並び替え',
            ],

            'reset' => [
                'label' => 'リセット',
            ],

        ],

    ],

    'columns' => [

        'actions' => [
            'label' => 'アクション',
        ],

        'editable' => [
            'saving' => '変更を保存中...',
            'saved' => '変更を保存しました。',
            'failure' => '保存を確認できませんでした。もう一度試す前にページを再読み込みしてください。',
            'unavailable' => 'この項目は編集できなくなりました。',
        ],

        'icon' => [

            'boolean' => [
                'true' => 'はい',
                'false' => 'いいえ',
            ],

        ],

        'select' => [

            'loading_message' => '読み込み中...',

            'no_options_message' => '利用可能なオプションはありません。',

            'no_search_results_message' => '条件に一致するオプションがありません。',

            'placeholder' => '選択してください',

            'searching_message' => '検索中...',

            'search_prompt' => '検索ワードを入力してください...',

        ],

        'text' => [

            'actions' => [
                'collapse_list' => ':count件非表示',
                'expand_list' => ':count件表示',
            ],

            'more_list_items' => 'あと:count件あります',

        ],

    ],

    'fields' => [

        'bulk_select_page' => [
            'label' => '一括操作の全項目の選択/解除。',
        ],

        'bulk_select_record' => [
            'label' => '一括操作のキー:keyの選択/解除。',
        ],

        'bulk_select_group' => [
            'label' => '一括操作のグループ:titleの選択/解除。',
        ],

        'search' => [
            'label' => '検索',
            'placeholder' => '検索',
            'indicator' => '検索',
        ],

    ],

    'summary' => [

        'heading' => 'サマリー',

        'subheadings' => [
            'all' => 'すべての:label',
            'group' => ':groupのサマリー',
            'page' => 'このページ',
        ],

        'summarizers' => [

            'average' => [
                'label' => '平均',
            ],

            'count' => [
                'label' => 'カウント',
            ],

            'sum' => [
                'label' => '合計',
            ],

        ],

    ],

    'actions' => [

        'disable_reordering' => [
            'label' => 'レコードの並び替えを終了',
        ],

        'enable_reordering' => [
            'label' => 'レコードの並び替え',
        ],

        'reorder_record' => [
            'label' => '項目:keyを並び替え',
        ],

        'move_record_up' => [
            'label' => ':labelを上に移動',
        ],

        'move_record_down' => [
            'label' => ':labelを下に移動',
        ],

        'filter' => [
            'label' => 'フィルタ',
        ],

        'group' => [
            'label' => 'グループ',
        ],

        'open_bulk_actions' => [
            'label' => '操作を開く',
        ],

        'column_manager' => [
            'label' => '列を切り替える',
        ],

        'toggle_record_content' => [
            'label' => '項目:keyを展開/折り畳む',
        ],

    ],

    'empty' => [

        'heading' => ':modelが見つかりません',

        'description' => ':modelを作成してください。',

    ],

    'filters' => [

        'actions' => [

            'apply' => [
                'label' => 'フィルタを適用',
            ],

            'remove' => [
                'label' => 'フィルタを解除',
            ],

            'remove_all' => [
                'label' => 'すべてのフィルタを解除',
                'tooltip' => 'すべてのフィルタを解除',
            ],

            'reset' => [
                'label' => 'リセット',
            ],

        ],

        'heading' => 'フィルタ',

        'indicator' => '有効なフィルタ',

        'multi_select' => [
            'placeholder' => '全件',
        ],

        'select' => [

            'placeholder' => '全件',

            'relationship' => [
                'empty_option_label' => 'なし',
            ],

        ],

        'trashed' => [

            'label' => '削除済みレコード',

            'only_trashed' => '削除済みレコードのみ',

            'with_trashed' => '削除済みレコード含む',

            'without_trashed' => '削除済みレコードを除く',

        ],

    ],

    'grouping' => [

        'fields' => [

            'group' => [
                'label' => 'グループ化',
            ],

            'direction' => [

                'label' => 'グループ順の方向',

                'options' => [
                    'asc' => '昇順',
                    'desc' => '降順',
                ],

            ],

        ],

    ],

    'loading' => '読み込み中...',

    'reorder_indicator' => 'ドラッグ＆ドロップでレコードを並び替え。',

    'reordering' => [
        'position' => ':label、:count件中:position番目。',
        'moved' => ':labelを:count件中:position番目に移動しました。',
    ],

    'result_count' => '{0} 結果がありません|{1} :count件の結果|[2,*] :count件の結果',

    'selection_indicator' => [

        'selected_count' => '1件選択済み|:count件選択済み',

        'actions' => [

            'select_all' => [
                'label' => ':count件すべて選択',
            ],

            'deselect_all' => [
                'label' => '全選択解除',
            ],

        ],

    ],

    'sorting' => [

        'fields' => [

            'column' => [
                'label' => '並び順',
            ],

            'direction' => [

                'label' => '並び変えの方向',

                'options' => [
                    'asc' => '昇順',
                    'desc' => '降順',
                ],

            ],

        ],

    ],

    'default_model_label' => 'レコード',

];
