<?php

namespace App\Services;

use App\Models\Lab;

class LearningPathService
{
    /** The accepted answers of the onboarding questionnaire. */
    public const QUESTIONS = [
        'experience' => ['beginner', 'basics', 'advanced'],
        'goal' => ['fundamentals', 'bug-bounty', 'api-auth', 'advanced'],
        'topic' => ['server-side', 'client-side', 'auth-api', 'mixed'],
    ];

    /** Track => stages => difficulty => category ids. Labs follow this order. */
    public const TRACKS = [
        'foundations' => [
            ['APPRENTICE' => ['information-disclosure', 'path-traversal', 'access-control-vulnerabilities', 'authentication']],
            ['APPRENTICE' => ['sql-injection', 'cross-site-scripting', 'cross-site-request-forgery-csrf', 'clickjacking', 'cross-origin-resource-sharing-cors']],
            ['APPRENTICE' => ['os-command-injection', 'server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection', 'file-upload-vulnerabilities', 'business-logic-vulnerabilities']],
        ],
        'server-exploitation' => [
            ['APPRENTICE' => ['sql-injection', 'path-traversal', 'os-command-injection', 'server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection', 'file-upload-vulnerabilities', 'nosql-injection']],
            ['PRACTITIONER' => ['sql-injection', 'path-traversal', 'os-command-injection', 'file-upload-vulnerabilities', 'nosql-injection']],
            [
                'PRACTITIONER' => ['server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection', 'server-side-template-injection', 'insecure-deserialization'],
                'EXPERT' => ['server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection', 'server-side-template-injection', 'insecure-deserialization', 'file-upload-vulnerabilities'],
            ],
        ],
        'client-side' => [
            ['APPRENTICE' => ['cross-site-scripting', 'cross-site-request-forgery-csrf', 'clickjacking', 'cross-origin-resource-sharing-cors']],
            ['PRACTITIONER' => ['cross-site-scripting', 'cross-site-request-forgery-csrf', 'clickjacking', 'cross-origin-resource-sharing-cors']],
            [
                'PRACTITIONER' => ['dom-based-vulnerabilities', 'prototype-pollution'],
                'EXPERT' => ['cross-site-scripting', 'dom-based-vulnerabilities', 'prototype-pollution'],
            ],
        ],
        'auth-api-logic' => [
            ['APPRENTICE' => ['access-control-vulnerabilities', 'authentication', 'business-logic-vulnerabilities', 'jwt', 'oauth-authentication', 'api-testing', 'graphql-api-vulnerabilities', 'race-conditions']],
            ['PRACTITIONER' => ['access-control-vulnerabilities', 'authentication', 'business-logic-vulnerabilities', 'jwt', 'oauth-authentication']],
            [
                'PRACTITIONER' => ['api-testing', 'graphql-api-vulnerabilities', 'race-conditions'],
                'EXPERT' => ['authentication', 'business-logic-vulnerabilities', 'jwt', 'oauth-authentication', 'api-testing', 'race-conditions'],
            ],
        ],
        'advanced-mastery' => [
            ['PRACTITIONER' => ['http-request-smuggling', 'web-cache-poisoning', 'http-host-header-attacks']],
            ['PRACTITIONER' => ['insecure-deserialization', 'server-side-template-injection', 'prototype-pollution', 'web-cache-deception', 'web-llm-attacks']],
            ['EXPERT' => [
                'cross-site-scripting', 'dom-based-vulnerabilities', 'server-side-request-forgery-ssrf', 'xml-external-entity-xxe-injection',
                'server-side-template-injection', 'insecure-deserialization', 'file-upload-vulnerabilities', 'authentication', 'jwt',
                'oauth-authentication', 'business-logic-vulnerabilities', 'race-conditions', 'api-testing', 'prototype-pollution',
                'http-host-header-attacks', 'web-cache-poisoning', 'web-cache-deception', 'web-llm-attacks', 'http-request-smuggling',
            ]],
        ],
    ];

    /**
     * @param  array{experience: string, goal: string, topic: string}  $answers
     */
    public static function recommend(array $answers): string
    {
        ['experience' => $experience, 'goal' => $goal, 'topic' => $topic] = $answers;

        return match (true) {
            $goal === 'fundamentals', $experience === 'beginner' && $topic === 'mixed' => 'foundations',
            $goal === 'advanced' && $experience !== 'beginner' => 'advanced-mastery',
            $topic === 'server-side' => 'server-exploitation',
            $topic === 'client-side' => 'client-side',
            $topic === 'auth-api', $goal === 'api-auth' => 'auth-api-logic',
            $experience === 'advanced' => 'advanced-mastery',
            default => 'server-exploitation',
        };
    }

    /**
     * @param  array<string, true>  $solvedMap  from User::solvedLabIdMap()
     * @return array{track: string, solved: int, total: int, pct: int, next: ?Lab, next_stage: ?int, stages: list<array{solved: int, total: int, labs: list<Lab>}>}
     */
    public static function progress(string $track, array $solvedMap): array
    {
        $catalog = SharedPageCache::catalog()->keyBy('id');
        $path = ['track' => $track, 'solved' => 0, 'total' => 0, 'pct' => 0, 'next' => null, 'next_stage' => null, 'stages' => []];

        foreach (self::TRACKS[$track] as $number => $rules) {
            $stage = ['solved' => 0, 'total' => 0, 'labs' => []];
            foreach ($rules as $difficulty => $categoryIds) {
                foreach ($categoryIds as $categoryId) {
                    // An owner can delete a category, the rest of the stage still works then.
                    foreach ($catalog->get($categoryId)?->labs->where('difficulty', $difficulty)->sortBy('sort_order') ?? [] as $lab) {
                        $stage['labs'][] = $lab->setRelation('category', $catalog[$categoryId]);
                        $stage['total']++;
                        if (isset($solvedMap[strtolower($lab->id)])) {
                            $stage['solved']++;
                        } elseif ($path['next'] === null) {
                            $path['next'] = $lab;
                            $path['next_stage'] = $number;
                        }
                    }
                }
            }
            $path['solved'] += $stage['solved'];
            $path['total'] += $stage['total'];
            $path['stages'][] = $stage;
        }
        // Rounded down, so 100% always means finished.
        $path['pct'] = intdiv($path['solved'] * 100, max(1, $path['total']));

        return $path;
    }
}
