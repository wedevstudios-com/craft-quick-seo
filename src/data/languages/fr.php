<?php

// What the content analysis knows about French.
return [
    // Kandel & Moles (1958): 207 − 1.015 × words/sentence − 73.6 × syllables/word.
    'readingEase' => [207, 1.015, 73.6],
    'vowels' => 'aeiouyàâäéèêëîïôöûùüÿœæ',
    'silentE' => true,
    // From here on, a sentence is long.
    'longSentence' => 20,
    // Endings that make another form of the same word.
    'forms' => [['', 's'], ['', 'x'], ['', 'e'], ['', 'es'], ['al', 'aux']],
    // Their full stop ends no sentence.
    'abbreviations' => [
        'dr', 'm', 'mm', 'mme', 'mlle', 'av', 'env', 'p. ex', 'cf', 'fig', 'st', 'ste',
    ],
    // Words that lead from one sentence to the next, with two to show as examples.
    'transitionExamples' => ['parce que', 'par exemple'],
    'transitions' => [
        'à cause de', 'ainsi', 'alors', 'après', 'au contraire', 'aussi', 'autrement dit', 'bien que', 'bref',
        'car', 'cependant', "c'est-à-dire", "d'abord", "d'ailleurs", 'de même', 'de plus', 'deuxièmement',
        'donc', 'du coup', 'également', 'en conclusion', 'en effet', 'en outre', 'en particulier', 'en résumé',
        'en revanche', 'en somme', 'enfin', 'ensuite', 'finalement', 'grâce à', 'mais', 'malgré', 'néanmoins',
        'notamment', 'par ailleurs', 'par conséquent', 'par contre', 'par exemple', 'parce que',
        'pour conclure', 'pourtant', 'premièrement', 'puis', 'puisque', 'tandis que', 'toutefois',
    ],
    // A heading that starts with one of these asks something.
    'questions' => [
        'que', "qu'est-ce", 'quoi', 'comment', 'pourquoi', 'quand', 'où', 'quel', 'quelle', 'quels', 'quelles',
        'qui', 'combien', 'est-ce',
    ],
    // Alternative texts that start with these repeat what screen readers say already.
    'imagePhrases' => [
        'image de', "image d'", 'photo de', "photo d'", 'illustration de', "illustration d'",
        "capture d'écran de",
    ],
];
