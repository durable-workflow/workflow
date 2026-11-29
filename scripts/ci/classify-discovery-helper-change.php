<?php

declare(strict_types=1);

/**
 * Normalize the two reviewed forms of the namespace task-selection guard.
 *
 * This is deliberately narrower than ignoring poll(): the method signature,
 * query projection, routing filters, returned task payload, and every other
 * statement remain byte-for-byte guarded by the replay corpus policy.
 *
 * @return array{source: string, count: int}|null
 */
function withNormalizedNamespaceTaskSelection(string $source): ?array
{
    $tokens = token_get_all($source, TOKEN_PARSE);
    $approved = array_map(
        static function (string $statement): array {
            $statementTokens = token_get_all("<?php\n" . $statement, TOKEN_PARSE);

            return array_values(array_map(
                static fn (array|string $token): string => is_array($token) ? $token[1] : $token,
                array_filter(
                    $statementTokens,
                    static fn (array|string $token): bool => ! is_array($token)
                        || ! in_array($token[0], [T_OPEN_TAG, T_WHITESPACE], true),
                ),
            ));
        },
        [
            <<<'PHP'
if ($namespace !== null) {
    $query->where($taskTable . '.namespace', $namespace);
}
PHP
            ,
            <<<'PHP'
if ($namespace !== null) {
    NamespaceScope::of([$namespace])->applyToOwnedTasks($query, $taskTable . '.namespace');
}
PHP
            ,
        ],
    );
    $polls = 0;
    $matches = [];

    for ($index = 0; $index < count($tokens); ++$index) {
        $token = $tokens[$index];
        if (! is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }

        $nameIndex = $index + 1;
        while (isset($tokens[$nameIndex]) && is_array($tokens[$nameIndex])
            && $tokens[$nameIndex][0] === T_WHITESPACE) {
            ++$nameIndex;
        }
        if (! isset($tokens[$nameIndex]) || ! is_array($tokens[$nameIndex])
            || $tokens[$nameIndex][0] !== T_STRING || $tokens[$nameIndex][1] !== 'poll') {
            continue;
        }
        ++$polls;

        $open = $nameIndex;
        while (isset($tokens[++$open]) && $tokens[$open] !== '{') {
            // Find the method body without normalizing its signature.
        }
        if (! isset($tokens[$open])) {
            return null;
        }

        $depth = 1;
        for ($cursor = $open + 1; isset($tokens[$cursor]) && $depth > 0; ++$cursor) {
            $current = $tokens[$cursor];
            if ($current === '{' || (is_array($current) && in_array(
                $current[0],
                [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES],
                true,
            ))) {
                ++$depth;
                continue;
            }
            if ($current === '}') {
                --$depth;
                continue;
            }
            if ($depth !== 1 || ! is_array($current) || $current[0] !== T_IF) {
                continue;
            }

            foreach ($approved as $expected) {
                $candidate = $cursor;
                $end = $cursor;
                foreach ($expected as $text) {
                    while (isset($tokens[$candidate]) && is_array($tokens[$candidate])
                        && $tokens[$candidate][0] === T_WHITESPACE) {
                        ++$candidate;
                    }
                    if (! isset($tokens[$candidate])
                        || (is_array($tokens[$candidate]) ? $tokens[$candidate][1] : $tokens[$candidate]) !== $text) {
                        continue 2;
                    }
                    $end = $candidate++;
                }
                $matches[] = [$cursor, $end];
                break;
            }
        }
    }

    if ($polls > 1 || count($matches) > 1) {
        return null;
    }
    if ($matches === []) {
        return [
            'source' => $source,
            'count' => 0,
        ];
    }

    [$start, $end] = $matches[0];
    $normalized = '';
    foreach ($tokens as $index => $token) {
        if ($index === $start) {
            $normalized .= 'if ($namespace !== null) { /* non-replay namespace task selection */ }';
        }
        if ($index < $start || $index > $end) {
            $normalized .= is_array($token) ? $token[1] : $token;
        }
    }

    return [
        'source' => $normalized,
        'count' => 1,
    ];
}

/** Task discovery and post-completion scheduling do not reconstruct workflow commands. */
function withoutNonReplayBridgeBodies(string $source): ?array
{
    $selection = withNormalizedNamespaceTaskSelection($source);
    if ($selection === null) {
        return null;
    }

    $tokens = token_get_all($selection['source'], TOKEN_PARSE);
    $normalized = '';
    $helpers = [];

    for ($index = 0; $index < count($tokens); ++$index) {
        $token = $tokens[$index];
        $normalized .= is_array($token) ? $token[1] : $token;

        if (! is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }

        $nameIndex = $index + 1;
        while (isset($tokens[$nameIndex]) && is_array($tokens[$nameIndex]) && $tokens[$nameIndex][0] === T_WHITESPACE) {
            ++$nameIndex;
        }

        if (! isset($tokens[$nameIndex]) || ! is_array($tokens[$nameIndex])
            || $tokens[$nameIndex][0] !== T_STRING
            || ! in_array($tokens[$nameIndex][1], ['nonEmptyStrings', 'markRunWaiting'], true)) {
            continue;
        }
        $name = $tokens[$nameIndex][1];

        while (isset($tokens[++$index]) && $tokens[$index] !== '{') {
            $normalized .= is_array($tokens[$index]) ? $tokens[$index][1] : $tokens[$index];
        }

        $normalized .= '{}';
        $depth = 1;
        while (isset($tokens[++$index]) && $depth > 0) {
            $current = $tokens[$index];
            if ($current === '{' || (is_array($current) && in_array(
                $current[0],
                [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES],
                true
            ))) {
                ++$depth;
            } elseif ($current === '}') {
                --$depth;
            }
        }

        // The loop has advanced past the closing brace.
        --$index;
        $helpers[$name] = ($helpers[$name] ?? 0) + 1;
    }

    return $helpers !== [] && max($helpers) === 1
        ? [
            'source' => $normalized,
            'helpers' => $helpers,
            'namespace_task_selection' => $selection['count'],
        ]
        : null;
}

try {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $base = withoutNonReplayBridgeBodies($input['base']);
    $current = withoutNonReplayBridgeBodies($input['current']);
    echo json_encode($base !== null && $current !== null && $base === $current, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    echo 'false';
}
