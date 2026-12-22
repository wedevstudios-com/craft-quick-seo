<?php

// What the content analysis knows about Dutch.
return [
    // Douma (1960): 206.835 − 0.93 × words/sentence − 77 × syllables/word.
    'readingEase' => [206.835, 0.93, 77],
    'vowels' => 'aeiouyáéèëïóöú',
    // From here on, a sentence is long.
    'longSentence' => 20,
    // Endings that make another form of the same word.
    'forms' => [['', 's'], ['', 'n'], ['', 'en'], ['', 'e']],
    // Their full stop ends no sentence.
    'abbreviations' => [
        'dr', 'dhr', 'mevr', 'prof', 'st', 'bijv', 'bv', 'nr', 'ca', 'o.a', 'd.w.z', 'incl', 'excl', 'evt',
        'fig',
    ],
    // Words that lead from one sentence to the next, with two to show as examples.
    'transitionExamples' => ['omdat', 'bijvoorbeeld'],
    'transitions' => [
        'aangezien', 'al met al', 'bijvoorbeeld', 'bovendien', 'daardoor', 'daarentegen', 'daarna', 'daarnaast',
        'daarom', 'dan', 'dus', 'echter', 'eerst', 'evenals', 'eveneens', 'evenzo', 'hierdoor', 'hoewel',
        'immers', 'in tegenstelling tot', 'integendeel', 'kortom', 'maar', 'met andere woorden', 'met name',
        'nadat', 'namelijk', 'niettemin', 'omdat', 'ondanks', 'ook', 'samenvattend', 'ten eerste', 'ten slotte',
        'ten tweede', 'tenslotte', 'terwijl', 'tevens', 'toch', 'tot slot', 'uiteindelijk', 'vervolgens',
        'want', 'zoals', 'zodat',
    ],
    // A heading that starts with one of these asks something.
    'questions' => [
        'wat', 'hoe', 'waarom', 'wanneer', 'waar', 'welke', 'welk', 'wie', 'kan', 'kun', 'is', 'zijn',
    ],
    // Alternative texts that start with these repeat what screen readers say already.
    'imagePhrases' => [
        'afbeelding van', 'foto van', 'plaatje van', 'illustratie van', 'schermafbeelding van',
    ],
];
