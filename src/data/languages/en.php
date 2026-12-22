<?php

// What the content analysis knows about English.
return [
    // Flesch (1948): 206.835 − 1.015 × words/sentence − 84.6 × syllables/word.
    'readingEase' => [206.835, 1.015, 84.6],
    // From here on, a sentence is long.
    'longSentence' => 20,
    // Endings that make another form of the same word.
    'forms' => [['', 's'], ['', 'es'], ['y', 'ies']],
    // Their full stop ends no sentence.
    'abbreviations' => [
        'dr', 'mr', 'mrs', 'ms', 'prof', 'sr', 'jr', 'st', 'vs', 'fig', 'approx', 'e.g', 'i.e',
    ],
    // Words that lead from one sentence to the next, with two to show as examples.
    'transitionExamples' => ['because', 'for example'],
    'transitions' => [
        'accordingly', 'additionally', 'afterward', 'afterwards', 'also', 'although', 'as a result', 'because',
        'besides', 'but', 'by contrast', 'consequently', 'conversely', 'even though', 'eventually', 'finally',
        'first', 'firstly', 'for example', 'for instance', 'furthermore', 'hence', 'however', 'in addition',
        'in conclusion', 'in contrast', 'in fact', 'in other words', 'in short', 'in summary', 'indeed',
        'instead', 'likewise', 'meanwhile', 'moreover', 'nevertheless', 'next', 'nonetheless',
        'on the other hand', 'otherwise', 'overall', 'previously', 'second', 'secondly', 'similarly', 'since',
        'so', 'specifically', 'still', 'subsequently', 'then', 'therefore', 'thus', 'to summarize',
        'ultimately', 'whereas', 'while', 'yet',
    ],
    // A heading that starts with one of these asks something.
    'questions' => [
        'what', 'how', 'why', 'when', 'where', 'which', 'who', 'whom', 'whose', 'can', 'could', 'does', 'do',
        'did', 'is', 'are', 'was', 'were', 'should', 'will', 'would', 'may',
    ],
    // Alternative texts that start with these repeat what screen readers say already.
    'imagePhrases' => [
        'image of', 'picture of', 'photo of', 'photograph of', 'graphic of', 'illustration of', 'screenshot of',
    ],
    // For the passive: a form of “to be” or “to get” before a participle.
    'passiveVerbs' => [
        'am', 'is', 'are', 'was', 'were', 'be', 'been', 'being', 'get', 'gets', 'got', 'gotten',
    ],
    'participles' => [
        'awoken', 'been', 'beaten', 'become', 'begun', 'bent', 'bitten', 'blown', 'broken', 'brought', 'built',
        'bought', 'caught', 'chosen', 'cut', 'dealt', 'done', 'drawn', 'driven', 'eaten', 'fallen', 'fed',
        'felt', 'fought', 'found', 'forgotten', 'forgiven', 'frozen', 'given', 'gone', 'grown', 'heard', 'held',
        'hidden', 'hit', 'hung', 'hurt', 'kept', 'known', 'laid', 'led', 'left', 'lent', 'let', 'lost', 'made',
        'meant', 'met', 'paid', 'put', 'read', 'ridden', 'run', 'said', 'seen', 'sent', 'set', 'shaken',
        'shown', 'shut', 'sold', 'sought', 'spent', 'spoken', 'stolen', 'struck', 'sung', 'taken', 'taught',
        'thought', 'thrown', 'told', 'torn', 'understood', 'won', 'woken', 'worn', 'written',
    ],
    // They end like participles, but aren’t any.
    'notParticiples' => [
        'bed', 'red', 'shed', 'need', 'seed', 'speed', 'feed', 'weed', 'indeed', 'tired', 'naked', 'wicked',
        'sacred',
    ],
];
