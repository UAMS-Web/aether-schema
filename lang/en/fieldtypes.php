<?php

declare(strict_types=1);

// The `schema_type` fieldtype's labels and Control Panel strings
return [
    'schema_type.title' => 'Schema Type',

    'schema_type.config.section_heading' => 'Schema Type',
    'schema_type.config.mode_display' => 'Mode',
    'schema_type.config.mode_instructions' => 'Chained: pick immediate subtypes step by step. Single: one combobox of the starting type(s) and every descendant type.',
    'schema_type.config.mode_chained' => 'Chained Drilldown',
    'schema_type.config.mode_single' => 'Single Dropdown',
    'schema_type.config.starting_types_display' => 'Starting Types',
    'schema_type.config.starting_types_instructions' => 'Types allowed as the root of the chain or as roots of the single dropdown. Default is `Thing`.',
    'schema_type.config.clearable_display' => 'Clearable',
    'schema_type.config.clearable_instructions' => 'Allow clearing each dropdown so the placeholder is shown again.',
    'schema_type.config.searchable_display' => 'Searchable',
    'schema_type.config.searchable_instructions' => 'Allow searching dropdown option lists.',
    'schema_type.config.multiple_display' => 'Multiple',
    'schema_type.config.multiple_instructions' => 'Allow selecting more than one type from the schema type dropdown.',
    'schema_type.config.default_display' => 'Default Value',
    'schema_type.config.default_instructions' => 'Default stored value for new entries (string or list of strings matching Multiple).',

    'schema_type.field.multi_typed_entity' => 'Multi Typed Entity',
    'schema_type.field.select_placeholder' => 'Select…',
    'schema_type.field.select_types' => 'Select Types',
    'schema_type.field.select_a_type' => 'Select a Type',
    'schema_type.field.starting_type' => 'Starting Type',
    'schema_type.field.subtype_of' => 'Subtype of :type',
    'schema_type.field.stop_here_use_type' => 'Stop here and use :type',
];
