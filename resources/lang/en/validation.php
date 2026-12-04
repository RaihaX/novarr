<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to tweak each of these messages here.
    |
    */

    'accepted'             => 'The :attribute must be accepted.',
    'active_url'           => 'The :attribute is not a valid URL.',
    'after'                => 'The :attribute must be a date after :date.',
    'after_or_equal'       => 'The :attribute must be a date after or equal to :date.',
    'alpha'                => 'The :attribute may only contain letters.',
    'alpha_dash'           => 'The :attribute may only contain letters, numbers, and dashes.',
    'alpha_num'            => 'The :attribute may only contain letters and numbers.',
    'array'                => 'The :attribute must be an array.',
    'before'               => 'The :attribute must be a date before :date.',
    'before_or_equal'      => 'The :attribute must be a date before or equal to :date.',
    'between'              => [
        'numeric' => 'The :attribute must be between :min and :max.',
        'file'    => 'The :attribute must be between :min and :max kilobytes.',
        'string'  => 'The :attribute must be between :min and :max characters.',
        'array'   => 'The :attribute must have between :min and :max items.',
    ],
    'boolean'              => 'The :attribute field must be true or false.',
    'confirmed'            => 'The :attribute confirmation does not match.',
    'date'                 => 'The :attribute is not a valid date.',
    'date_format'          => 'The :attribute does not match the format :format.',
    'different'            => 'The :attribute and :other must be different.',
    'digits'               => 'The :attribute must be :digits digits.',
    'digits_between'       => 'The :attribute must be between :min and :max digits.',
    'dimensions'           => 'The :attribute has invalid image dimensions.',
    'distinct'             => 'The :attribute field has a duplicate value.',
    'email'                => 'The :attribute must be a valid email address.',
    'exists'               => 'The selected :attribute is invalid.',
    'file'                 => 'The :attribute must be a file.',
    'filled'               => 'The :attribute field must have a value.',
    'image'                => 'The :attribute must be an image.',
    'in'                   => 'The selected :attribute is invalid.',
    'in_array'             => 'The :attribute field does not exist in :other.',
    'integer'              => 'The :attribute must be an integer.',
    'ip'                   => 'The :attribute must be a valid IP address.',
    'ipv4'                 => 'The :attribute must be a valid IPv4 address.',
    'ipv6'                 => 'The :attribute must be a valid IPv6 address.',
    'json'                 => 'The :attribute must be a valid JSON string.',
    'max'                  => [
        'numeric' => 'The :attribute may not be greater than :max.',
        'file'    => 'The :attribute may not be greater than :max kilobytes.',
        'string'  => 'The :attribute may not be greater than :max characters.',
        'array'   => 'The :attribute may not have more than :max items.',
    ],
    'mimes'                => 'The :attribute must be a file of type: :values.',
    'mimetypes'            => 'The :attribute must be a file of type: :values.',
    'min'                  => [
        'numeric' => 'The :attribute must be at least :min.',
        'file'    => 'The :attribute must be at least :min kilobytes.',
        'string'  => 'The :attribute must be at least :min characters.',
        'array'   => 'The :attribute must have at least :min items.',
    ],
    'not_in'               => 'The selected :attribute is invalid.',
    'numeric'              => 'The :attribute must be a number.',
    'present'              => 'The :attribute field must be present.',
    'regex'                => 'The :attribute format is invalid.',
    'required'             => 'The :attribute field is required.',
    'required_if'          => 'The :attribute field is required when :other is :value.',
    'required_unless'      => 'The :attribute field is required unless :other is in :values.',
    'required_with'        => 'The :attribute field is required when :values is present.',
    'required_with_all'    => 'The :attribute field is required when :values is present.',
    'required_without'     => 'The :attribute field is required when :values is not present.',
    'required_without_all' => 'The :attribute field is required when none of :values are present.',
    'same'                 => 'The :attribute and :other must match.',
    'size'                 => [
        'numeric' => 'The :attribute must be :size.',
        'file'    => 'The :attribute must be :size kilobytes.',
        'string'  => 'The :attribute must be :size characters.',
        'array'   => 'The :attribute must contain :size items.',
    ],
    'string'               => 'The :attribute must be a string.',
    'timezone'             => 'The :attribute must be a valid zone.',
    'unique'               => 'The :attribute has already been taken.',
    'uploaded'             => 'The :attribute failed to upload.',
    'url'                  => 'The :attribute format is invalid.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'attribute-name' => [
            'rule-name' => 'custom-message',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap attribute place-holders
    | with something more reader friendly such as E-Mail Address instead
    | of "email". This simply helps us make messages a little cleaner.
    |
    | Novarr: a message names a field the way its form labels it ("The source
    | page format is invalid."), never by its internal key ("translator_url").
    | A key whose label differs from form to form ("url") is named where it
    | is validated instead (the validate() call's attributes).
    |
    */

    'attributes' => [

        // Add and edit a series (novels/create, novels/edit)
        'translator_url' => 'source page',
        'novelupdates_url' => 'NovelUpdates page',
        'chapter_url' => 'chapter address prefix',
        'alternative_url' => 'alternative chapter address',
        'no_of_chapters' => 'total chapters',
        'group_id' => 'source site',
        'language_id' => 'language',
        'unique_id' => 'source ID',
        'origin_language' => 'original language',
        'series_index' => 'number in series',
        'image' => 'cover image',

        // Settings (SettingsController::fields(): their labels)
        'kindle_email' => 'Kindle email',
        'summary_email' => 'daily summary recipient',
        'summary_time' => 'daily summary time',
        'summary_readers' => 'send readers their daily summary',
        'auto_kindle' => 'auto-send completed novels to Kindle',
        'flaresolverr_url' => 'FlareSolverr URL',
        'scrape_min_delay' => 'min delay between chapters',
        'scrape_max_delay' => 'max delay between chapters',
        'scrape_adaptive' => 'adaptive download pace',
        'scrape_fastest_delay' => 'fastest delay',
        'min_chapter_words' => 'minimum words per chapter',
        'max_chapters_per_novel_per_run' => 'max chapters per novel per run',
        'max_run_minutes' => 'max run length',
        'max_parallel_lanes' => 'sources downloading at once',
        'novelupdates_match_threshold' => 'NovelUpdates match threshold',
        'snapshots_enabled' => 'save failure snapshots',
        'snapshots_keep_per_novel' => 'snapshots kept per novel',
        'snapshots_days' => 'snapshot retention',
        'requests_max_pending' => 'pending requests per reader',
        'notification_webhook_url' => 'notification webhook',
        'discover_offered' => 'sources when adding',
        'discover_offered.*' => 'source',
        'discover_shown' => 'sources when adding',
        'discover_shown.*' => 'source',

        // Account and sign-in
        'current_password' => 'current password',
        'password_confirmation' => 'password again',
        'send_to_email' => 'send-to address',

        // Downloads settings (downloads/index)
        'auto_search' => 'search the wanted list by itself',
        'auto_grab' => 'grab a clear match by itself',
        'auto_approve' => 'add a downloaded ePub at once',
        'min_seeders' => 'seeders a torrent needs',
        'searches_per_day' => 'searches a day',
        'prefer_protocol' => 'try first',

        // Book review search (books/review)
        'q_title' => 'title',
        'q_author' => 'author',
        'q_isbn' => 'ISBN',

        // Requests (the dialogs and the owner's approve)
        'release_date' => 'release date',

        // Search boxes, and the fields a page sends for you
        'q' => 'search',
        'novel_id' => 'series',
        'novel_ids' => 'series',
        'novel_ids.*' => 'series',
        'audiobook_id' => 'audiobook',
        'chapter_id' => 'chapter',
        'anchor_id' => 'chapter',
        'request_id' => 'request',
        'search_id' => 'search',
        'auto_read' => 'mark as read',
        'position_ms' => 'position',
        'played_ms' => 'time listened',
        'recorded_at' => 'time',
        'max_width' => 'width',
        'per_page' => 'page size',
        'device_id' => 'device',
        'device_name' => 'device name',
    ],

];
