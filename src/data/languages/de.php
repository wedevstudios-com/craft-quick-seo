<?php

// What the content analysis knows about German.
return [
    // Amstad (1978): 180 − words/sentence − 58.5 × syllables/word.
    'readingEase' => [180, 1, 58.5],
    'vowels' => 'aeiouyäöü',
    // From here on, a sentence is long.
    'longSentence' => 20,
    // Endings that make another form of the same word.
    'forms' => [['', 'e'], ['', 'n'], ['', 'en'], ['', 'er'], ['', 's'], ['', 'es']],
    // Their full stop ends no sentence.
    'abbreviations' => [
        'dr', 'prof', 'st', 'bzw', 'ca', 'nr', 'inkl', 'zzgl', 'evtl', 'ggf', 'vgl', 'z. b', 'z.b', 'u. a',
        'u.a', 'd. h', 'd.h', 'str', 'abb',
    ],
    // “4. Juni”: neither does the one after a day.
    'ordinals' => true,
    // Words that lead from one sentence to the next, with two to show as examples.
    'transitionExamples' => ['weil', 'zum Beispiel'],
    'transitions' => [
        'aber', 'allerdings', 'also', 'andererseits', 'anschließend', 'auch', 'außerdem', 'beispielsweise',
        'bevor', 'dadurch', 'dagegen', 'daher', 'damit', 'danach', 'dann', 'darum', 'dennoch', 'deshalb',
        'deswegen', 'doch', 'ebenfalls', 'ebenso', 'einerseits', 'endlich', 'erstens', 'ferner', 'folglich',
        'gleichzeitig', 'hingegen', 'im gegensatz dazu', 'indem', 'insbesondere', 'jedoch', 'kurz gesagt',
        'mit anderen worten', 'nachdem', 'nämlich', 'obwohl', 'schließlich', 'sodass', 'somit', 'später',
        'stattdessen', 'trotzdem', 'umgekehrt', 'während', 'weil', 'weiterhin', 'zudem', 'zuerst', 'zuletzt',
        'zum beispiel', 'zunächst', 'zusammenfassend', 'zweitens',
    ],
    // A heading that starts with one of these asks something.
    'questions' => [
        'was', 'wie', 'warum', 'wieso', 'weshalb', 'wann', 'wo', 'woher', 'wohin', 'welche', 'welcher',
        'welches', 'wer', 'wen', 'wem', 'kann', 'können', 'ist', 'sind', 'soll', 'sollte', 'gibt',
    ],
    // Alternative texts that start with these repeat what screen readers say already.
    'imagePhrases' => [
        'bild von', 'bild eines', 'bild einer', 'foto von', 'foto eines', 'foto einer', 'grafik von',
        'abbildung von', 'abbildung eines', 'abbildung einer', 'screenshot von', 'illustration von',
    ],
];
