<?php

use wedevstudios\quickseo\helpers\Csv;

it('writes files that spreadsheets read, and never run', function() {
    $csv = Csv::encode([['Name', 'Score'], ['Räder, "neu"', 70], ['=HYPERLINK("https://x.test")', -3], ['@a', null], ["-1+2\nb", '-5']]);

    expect($csv)->toBe("\xEF\xBB\xBFName,Score\n\"Räder, \"\"neu\"\"\",70\n\"'=HYPERLINK(\"\"https://x.test\"\")\",-3\n'@a,\n\"'-1+2\nb\",-5\n");
});
