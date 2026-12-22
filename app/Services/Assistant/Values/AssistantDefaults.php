<?php

declare(strict_types=1);

namespace App\Services\Assistant\Values;

/**
 * The rows every installation starts with: the default categories and the
 * well-known settings. {@see \Database\Seeders\AssistantDefaultsSeeder}
 * writes them — on a fresh install and again after the identity/content
 * transform.
 */
final class AssistantDefaults
{
    public const array CATEGORIES = [
        'assistants.categories.academic_writing',
        'assistants.categories.computer_science',
        'assistants.categories.study_tools',
        'assistants.categories.science',
        'assistants.categories.campus_life',
        'assistants.categories.research',
        'assistants.categories.math',
        'assistants.categories.languages',
    ];

    /**
     * The well-known settings by key: the select's options (the empty string
     * is "not set") and the prompt template the chosen value feeds.
     *
     * @return array<string, array{options: list<string>, prompt_template: string}>
     */
    public static function settings(): array
    {
        return [
            'language' => [
                'options' => ['', 'en', 'de'],
                'prompt_template' => AssistantPromptTemplate::LANGUAGE,
            ],
            'formality' => [
                'options' => ['', 'casual', 'balanced', 'professional', 'academic'],
                'prompt_template' => AssistantPromptTemplate::FORMALITY,
            ],
            'answer_style' => [
                'options' => ['', 'concise', 'balanced', 'detailed'],
                'prompt_template' => AssistantPromptTemplate::ANSWER_STYLE,
            ],
        ];
    }
}
