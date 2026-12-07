<?php
// Helpers: find paragraph text, split into sentences, locate sentence index, and build 3-sentence window.

function nslc_find_closest_paragraph_text( DOMElement $anchor ) {
    // Walk up to find a <p> or block element with meaningful text
    $node = $anchor;
    while ( $node && $node->nodeType === XML_ELEMENT_NODE ) {
        if ( in_array( strtolower( $node->nodeName ), ['p','div','article','section','li'], true ) ) {
            $text = trim( $node->textContent );
            if ( mb_strlen( $text ) > 0 ) {
                return $text;
            }
        }
        $node = $node->parentNode;
    }
    // fallback to parent node text or anchor text
    return trim( $anchor->ownerDocument->saveHTML($anchor) );
}

function nslc_split_sentences( $text ) {
    $text = trim( preg_replace('/\s+/', ' ', $text) );
    if ( $text === '' ) {
        return [];
    }
    // Split on punctuation followed by whitespace and an uppercase letter (rough heuristic)
    $parts = preg_split('/(?<=[.?!])\s+(?=\p{Lu})/u', $text);
    if ( $parts === false ) {
        return [$text];
    }
    // Trim sentences
    return array_values(array_filter(array_map('trim', $parts)));
}

function nslc_find_sentence_index_for_link( $sentences, $href, $anchor_text ) {
    foreach ( $sentences as $i => $s ) {
        if ( mb_stripos( $s, $anchor_text ) !== false ) {
            return $i;
        }
        if ( mb_stripos( $s, $href ) !== false ) {
            return $i;
        }
    }
    // fallback: find the sentence with most words in common with anchor text
    if ( $anchor_text ) {
        $best = -1; $bestScore = 0;
        $tokens = preg_split('/\s+/', mb_strtolower($anchor_text));
        foreach ( $sentences as $i => $s ) {
            $score = 0;
            foreach ( $tokens as $t ) { if ($t && mb_stripos($s, $t) !== false) $score++; }
            if ( $score > $bestScore ) { $bestScore = $score; $best = $i; }
        }
        if ( $best !== -1 ) return $best;
    }
    return 0;
}

function nslc_build_three_sentence_context( $sentences, $index ) {
    $count = count($sentences);
    if ( $count === 0 ) {
        return ['before'=>'','sentence'=>'','after'=>''];
    }
    $prev = $index > 0 ? $sentences[$index - 1] : '';
    $curr = isset($sentences[$index]) ? $sentences[$index] : $sentences[max(0, $count-1)];
    $next = $index < $count - 1 ? $sentences[$index + 1] : '';
    return ['before' => $prev, 'sentence' => $curr, 'after' => $next];
}