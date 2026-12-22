<?php

// What the content analysis knows about Spanish.
return [
    // Fernández Huerta (1959): 206.84 − 1.02 × words/sentence − 60 × syllables/word.
    'readingEase' => [206.84, 1.02, 60],
    'vowels' => 'aeiouáéíóúü',
    // From here on, a sentence is long.
    'longSentence' => 25,
    // Endings that make another form of the same word.
    'forms' => [['', 's'], ['', 'es'], ['z', 'ces']],
    // Their full stop ends no sentence.
    'abbreviations' => [
        'dr', 'dra', 'sr', 'sra', 'srta', 'av', 'p. ej', 'aprox', 'núm', 'pág', 'fig', 'ee', 'uu',
    ],
    // Words that lead from one sentence to the next, with two to show as examples.
    'transitionExamples' => ['porque', 'por ejemplo'],
    'transitions' => [
        'a continuación', 'a pesar de', 'además', 'antes', 'así que', 'asimismo', 'aunque', 'como resultado',
        'con todo', 'dado que', 'de hecho', 'de manera que', 'de modo que', 'del mismo modo', 'después',
        'en cambio', 'en conclusión', 'en consecuencia', 'en definitiva', 'en general', 'en particular',
        'en primer lugar', 'en realidad', 'en resumen', 'en segundo lugar', 'en suma', 'entonces', 'es decir',
        'finalmente', 'igualmente', 'incluso', 'luego', 'mientras', 'mientras tanto', 'no obstante', 'o sea',
        'para concluir', 'para empezar', 'pero', 'por consiguiente', 'por ejemplo', 'por el contrario',
        'por eso', 'por lo tanto', 'por otra parte', 'por otro lado', 'por tanto', 'por último', 'porque',
        'primero', 'pues', 'puesto que', 'sin embargo', 'sobre todo', 'también', 'tampoco', 'ya que',
    ],
    // A heading that starts with one of these asks something.
    'questions' => [
        'qué', 'cómo', 'por qué', 'cuándo', 'dónde', 'cuál', 'cuáles', 'quién', 'quiénes', 'cuánto', 'cuánta',
        'cuántos', 'cuántas',
    ],
    // Alternative texts that start with these repeat what screen readers say already.
    'imagePhrases' => [
        'imagen de', 'foto de', 'fotografía de', 'ilustración de', 'gráfico de', 'captura de pantalla de',
    ],
];
