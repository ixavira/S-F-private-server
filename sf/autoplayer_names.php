<?php

declare(strict_types=1);

/**
 * Server-side reproduction of the client's RandomNameGenerator.
 * The client builds two validated three-part words, capitalizes them and keeps
 * the complete name below 17 characters.
 */
function sf_ap_native_random_name(): string
{
    for ($attempt = 0; $attempt < 500; $attempt++) {
        $name = sf_ap_native_name_word() . ' ' . sf_ap_native_name_word();
        if (strlen($name) < 17) {
            return $name;
        }
    }
    throw new RuntimeException('Native character name generator exhausted its retry budget.');
}

function sf_ap_native_name_word(): string
{
    for ($attempt = 0; $attempt < 500; $attempt++) {
        $word = sf_ap_native_syllable(1) . sf_ap_native_syllable(2) . sf_ap_native_syllable(3);
        if ($word !== '' && sf_ap_native_word_is_valid($word)) {
            return strtoupper($word[0]) . substr($word, 1);
        }
    }
    throw new RuntimeException('Native character word generator exhausted its retry budget.');
}

function sf_ap_native_syllable(int $place): string
{
    if ($place === 1) {
        $starts = [
            '', 'b', 'c', 'd', 'f', 'g', 'h', 'j', 'k', 'l', 'm', 'n', 'p', 'qu', 's', 't', 'v',
            'w', 'x', 'y', 'z', 'th', 'ph', 'ch', 'sch', 'au', 'eu', 'br', 'gn', 'kr', 'kl', 'pr', 'st', 'sp',
        ];
        $start = $starts[random_int(0, count($starts) - 1)];
        if ($start === 'au' || $start === 'eu') {
            return $start;
        }
        $vowels = $start === 'qu'
            ? ['a', 'e', 'i', 'o']
            : ($start === 'y' ? ['a', 'e', 'i', 'o', 'u'] : ['a', 'e', 'i', 'o', 'u', 'y']);
        return $start . $vowels[random_int(0, count($vowels) - 1)];
    }

    if ($place === 2) {
        $joins = [
            'b', 'r', 'd', 'k', 'l', 'm', 'n', 'p', 'rd', 'r', 'st', 'v', 'w', 'x', 'ck', 'l',
            'm', 'n', 'pp', 'lp', 'mp', 'r', 'rp', 'lt', 'ls', 'rk', 'nt', 'nd', 'x', 'y', 'ss', '',
        ];
        $vowels = ['a', 'e', 'i', 'o', 'y', 'au', 'eu', 'u'];
        return $joins[random_int(0, count($joins) - 1)] . $vowels[random_int(0, count($vowels) - 1)];
    }

    if ($place === 3) {
        $joins = ['b', 'ch', 'chr', 'd', 'ph', 'g', 'k', 'l', 'm', 'r', 'st'];
        $vowels = ['a', 'e', 'i', 'o', 'y', 'i', 'o', 'u'];
        $ends = ['ck', 'd', 'k', 'n', 'r', 's', 'st', 'x', 'y', ''];
        return $joins[random_int(0, count($joins) - 1)]
            . $vowels[random_int(0, count($vowels) - 1)]
            . $ends[random_int(0, count($ends) - 1)];
    }

    return '';
}

function sf_ap_native_word_is_valid(string $word): bool
{
    $badWords = ['fuck', 'cunt', 'shit', 'piss', 'cock', 'pedo', 'dick', 'sex', 'yi'];
    foreach ($badWords as $badWord) {
        if (str_contains($word, $badWord)) {
            return false;
        }
    }

    $specialCount = 0;
    $consonantPairCount = 0;
    $previousHardConsonant = false;
    $length = strlen($word);
    for ($i = 0; $i < $length; $i++) {
        $char = $word[$i];
        if (str_contains('aeiou', $char)) {
            $previousHardConsonant = false;
        } elseif ($char === 'y') {
            // The client treats y as neutral: it neither starts nor clears a
            // hard-consonant run.
        } else {
            if ($previousHardConsonant) {
                $consonantPairCount++;
            }
            $previousHardConsonant = true;
        }

        if ($char === 'x' || $char === 'y') {
            $specialCount++;
        }
        if ($i + 1 < $length && in_array(substr($word, $i, 2), ['au', 'eu', 'ei', 'qu', 'ph', 'pp'], true)) {
            $specialCount++;
        }
    }
    return $specialCount <= 1 && $consonantPairCount <= 1;
}

/** @return array{name:string,style:string} */
function sf_ap_player_name_candidate(): array
{
    if (random_int(1, 100) <= 14) {
        $first = ['Aelora', 'Caelen', 'Eira', 'Elara', 'Elyra', 'Liora', 'Lyra', 'Nyra', 'Rowan', 'Selene', 'Sylas', 'Vaela'];
        $last = ['Ash', 'Bloom', 'Dawn', 'Ember', 'Frost', 'Moon', 'Raven', 'Rune', 'Shade', 'Thorne', 'Vale', 'Wren'];
        return [
            'name' => $first[random_int(0, count($first) - 1)] . ' ' . $last[random_int(0, count($last) - 1)],
            'style' => 'curated',
        ];
    }
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $name = sf_ap_native_random_name();
        if (sf_ap_player_name_is_server_valid($name)) {
            return ['name' => $name, 'style' => 'native'];
        }
    }
    throw new RuntimeException('Native character name did not pass server validation.');
}

function sf_ap_player_name_is_server_valid(string $name): bool
{
    if ($name === '' || strlen($name) > 26 || !preg_match('/^[A-Za-z ]+$/D', $name)) {
        return false;
    }
    $lower = strtolower($name);
    foreach (['admin', 'tulaj', 'owner', 'system', 'nigger', 'hitler', 'jude', 'fuck', 'dev'] as $blocked) {
        if (str_contains($lower, $blocked)) {
            return false;
        }
    }
    return true;
}
