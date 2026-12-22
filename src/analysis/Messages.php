<?php

namespace wedevstudios\quickseo\analysis;

use Craft;

/**
 * What the checks say: a sentence for each finding, and what to do about it.
 */
final class Messages
{
    /**
     * @return array{title: string, detail: string}
     */
    public static function of(Check $check): array
    {
        [$title, $detail] = self::for("$check->id.$check->finding", $check->values);

        return ['title' => $title, 'detail' => $detail];
    }

    /**
     * The messages of the checks that run in the browser, for it to fill in.
     *
     * @return array<string, array{string, string}>
     */
    public static function templates(): array
    {
        $templates = [];
        foreach ([
            'title' => ['good', 'long', 'short'],
            'description' => ['good', 'missing', 'content', 'long', 'short'],
            'keyword' => ['none'],
            'keyword-length' => ['long'],
            'keyword-title' => ['good', 'words', 'none'],
            'keyword-description' => ['good', 'none'],
            'keyword-intro' => ['good', 'words', 'none'],
            'keyword-address' => ['good', 'none'],
            'keyword-text' => ['good', 'none', 'repeated', 'headings'],
            'keyword-image' => ['good', 'none'],
        ] as $id => $findings) {
            foreach ($findings as $finding) {
                $templates["$id.$finding"] = self::for("$id.$finding");
            }
        }

        return $templates;
    }

    /**
     * What the lists around the checks say, for the browser.
     *
     * @return array<string, mixed>
     */
    public static function strings(): array
    {
        return [
            'good' => Craft::t('quick-seo', 'Good'),
            'warn' => Craft::t('quick-seo', 'Needs work'),
            'bad' => Craft::t('quick-seo', 'Poor'),
            // Numbers have several plural forms in many languages, so they're all made here.
            'toGood' => array_map(static fn(int $number): string => Craft::t('quick-seo', 'Fix {number, plural, =1{one thing} other{# things}} to reach “Good”.', ['number' => $number]), range(1, 30)),
            'fixes' => array_map(static fn(int $number): string => Craft::t('quick-seo', '{number, plural, =1{One thing} other{# things}} to fix', ['number' => $number]), range(1, 30)),
            'isGood' => Craft::t('quick-seo', 'This page is good. What’s left is up to you.'),
            'isPerfect' => Craft::t('quick-seo', 'Every check is fine.'),
            'keywordPlaces' => Craft::t('quick-seo', 'The keyword is {places}'),
            'places' => [
                'keyword-title' => Craft::t('quick-seo', 'in the title'),
                'keyword-description' => Craft::t('quick-seo', 'in the description'),
                'keyword-address' => Craft::t('quick-seo', 'in the address'),
                'keyword-intro' => Craft::t('quick-seo', 'in the first paragraph'),
                'keyword-image' => Craft::t('quick-seo', 'in an image’s alternative text'),
            ],
            'missingIn' => Craft::t('quick-seo', 'It isn’t {places}.'),
            'missing' => [
                'title' => Craft::t('quick-seo', 'in the title'),
                'description' => Craft::t('quick-seo', 'in the description'),
                'text' => Craft::t('quick-seo', 'in the text'),
            ],
            'missingNowhere' => Craft::t('quick-seo', 'It’s in the title, the description and the text.'),
            'go' => [
                'title' => Craft::t('quick-seo', 'Go to the title'),
                'description' => Craft::t('quick-seo', 'Go to the description'),
                'keywords' => Craft::t('quick-seo', 'Go to the focus keywords'),
            ],
            'image' => Craft::t('quick-seo', '“{name}” in the {field} field.'),
            'openImage' => Craft::t('quick-seo', 'Open the image'),
            'openNamed' => Craft::t('quick-seo', 'Open “{name}”'),
        ];
    }

    /**
     * @param array<string, string|int> $values Without any, the placeholders stay
     * @return array{string, string}
     */
    private static function for(string $key, array $values = []): array
    {
        $t = static fn(string $message): string => Craft::t('quick-seo', $message, $values);

        return match ($key) {
            'title.good' => [$t('The title fits'), ''],
            'title.long' => [$t('The title is too long'), $t('It takes {width} of {limit} pixels, so search results may cut off its end.')],
            'title.short' => [$t('The title is short'), $t('There’s room to say what people find on this page.')],
            'description.good' => [$t('The description fits'), ''],
            'description.missing' => [$t('There’s no description'), $t('Write one or two sentences that say what people find on this page.')],
            'description.content' => [$t('Nobody wrote a description'), $t('Search engines get the start of the text instead. One or two sentences about the whole page work better.')],
            'description.long' => [$t('The description is too long'), $t('Search results may cut off its end. Say what matters most first.')],
            'description.short' => [$t('The description is short'), $t('There’s room for one or two sentences that say what people find on this page.')],
            'keyword.none' => [$t('There’s no focus keyword'), $t('Add the words people would search for, and the checks look for them in this page.')],
            'keyword-length.long' => [$t('The keyword “{keyword}” is long'), $t('Few people search for exactly these words. Two to four usually work better.')],
            'keyword-title.good' => [$t('The title has the keyword'), ''],
            'keyword-title.words' => [$t('The title has the words of “{keyword}”, but not next to each other'), $t('Put them together if it still reads well.')],
            'keyword-title.none' => [$t('The title doesn’t have the keyword “{keyword}”'), $t('It’s the first thing people read in search results.')],
            'keyword-description.good' => [$t('The description has the keyword'), ''],
            'keyword-description.none' => [$t('The description doesn’t have the keyword “{keyword}”'), $t('Search results often show the words people searched for in bold.')],
            'keyword-intro.good' => [$t('The first paragraph has the keyword'), ''],
            'keyword-intro.words' => [$t('The first paragraph has the words of “{keyword}”, but not next to each other'), $t('Put them together if it still reads well.')],
            'keyword-intro.none' => [$t('The first paragraph doesn’t have the keyword “{keyword}”'), $t('Say early what the page is about.')],
            'keyword-address.good' => [$t('The address has the keyword'), ''],
            'keyword-address.none' => [$t('The address doesn’t have the keyword “{keyword}”'), $t('That’s worth changing for a new page. Leave the address of a page that people know as it is.')],
            'keyword-text.good' => [$t('The text uses the keyword naturally'), ''],
            'keyword-text.none' => [$t('The text doesn’t have the keyword “{keyword}”'), $t('Write about it, or choose a keyword that says what the text is about.')],
            'keyword-text.repeated' => [$t('The text repeats the keyword “{keyword}” too often'), $t('Use other words for it in some places. Search engines understand them.')],
            'keyword-text.headings' => [$t('No heading uses the keyword “{keyword}”'), $t('Use it where it fits.')],
            'keyword-image.good' => [$t('An image’s alternative text has the keyword'), ''],
            'keyword-image.none' => [$t('No image’s alternative text has the keyword “{keyword}”'), $t('Mention it if an image shows it.')],

            'length.good' => [$t('The text has {words, plural, one{# word} other{# words}}'), ''],
            'length.empty' => [$t('There’s no text yet'), ''],
            'length.short' => [$t('The text has only {words, plural, one{# word} other{# words}}'), $t('Pages that answer a question well usually need 300 words or more.')],
            'links.good' => [$t('The page has links to {number, plural, =1{another page} other{# other pages}}'), ''],
            'links.none' => [$t('The text has no links to other pages of this site'), $t('Link to pages that help people go on from here.')],
            'sources.good' => [$t('The page has links to other sites'), ''],
            'sources.none' => [$t('The text has no links to other sites'), $t('A link to a source makes it easier to trust what you say.')],
            'images.good' => [$t('The page has {number, plural, =1{an image} other{# images}}'), ''],
            'images.none' => [$t('The page has no image'), $t('A picture explains many things faster, and can appear in image search.')],
            'alt.good' => [$t('Every image has an alternative text'), ''],
            'alt.missing' => [$t('{number, plural, =1{One image has} other{# images have}} no alternative text'), $t('Say what it shows, for people who can’t see it and for image search.')],
            'alt-quality.good' => [$t('The alternative texts are the right length'), ''],
            'alt-quality.words' => [$t('An alternative text repeats a word many times'), $t('Say once what the image shows. Repeating keywords looks like spam.')],
            'alt-quality.file' => [$t('An alternative text is the name of a file'), $t('Say what the image shows instead.')],
            'alt-quality.phrase' => [$t('An alternative text starts with words like “image of”'), $t('Screen readers say that it’s an image already.')],
            'alt-quality.short' => [$t('An alternative text is very short'), $t('Say what the image shows in a few words.')],
            'alt-quality.long' => [$t('An alternative text is longer than {limit} characters'), $t('Screen readers can’t pause in it. Put the details in the text.')],
            'alt-quality.same' => [$t('Different images have the same alternative text'), $t('Say what makes each of them different.')],
            'headings.good' => [$t('Headings are in order'), ''],
            'headings.main' => [$t('The text has a main heading of its own'), $t('The page’s title is the main heading already. Make “{heading}” a second-level heading.')],
            'headings.skipped' => [$t('A heading skips a level'), $t('“{heading}” is a level {level} heading after a level {before} heading.')],
            'answer.good' => [$t('The first paragraph gets to the point'), ''],
            'answer.long' => [$t('The first paragraph is long'), $t('Search results and AI assistants quote short answers. Say what matters most in {limit} words or less.')],
            'answer.question' => [$t('The first paragraph only asks a question'), $t('Give the answer right there. Search results and AI assistants can quote it.')],
            'questions.good' => [$t('A heading asks what people want to know'), ''],
            'questions.none' => [$t('No heading is a question'), $t('A question that people ask, with its answer below, is easy to find and to quote.')],
            'lists.good' => [$t('The text has a list or a table'), ''],
            'lists.none' => [$t('The text has no list or table'), $t('Steps, options and comparisons are easier to take in that way.')],
            'author.good' => [$t('The page says who wrote it'), ''],
            'author.none' => [$t('The page has no author with a name'), $t('Enter a full name in the author’s user account. People trust a text more when they know who wrote it.')],
            'author.nobody' => [$t('The author is called “{name}”'), $t('Enter a person’s name in the user account. People trust a text more when they know who wrote it.')],
            'age.old' => [$t('The page last changed {months, plural, one{# month} other{# months}} ago'), $t('Check whether everything is still right.')],
            'ease.good' => [$t('Easy to read: short sentences, common words'), ''],
            'ease.fair' => [$t('The text is a little hard to read'), $t('Its reading ease is {ease} of 100, and 60 is a good goal. Use shorter sentences and simpler words.')],
            'ease.hard' => [$t('The text is hard to read'), $t('Its reading ease is {ease} of 100, and 60 is a good goal. Use shorter sentences and simpler words.')],
            'ease.language' => [$t('How easy the text is to read can’t be checked in this language'), ''],
            'sentences.good' => [$t('Few sentences are long'), ''],
            'sentences.long' => [$t('Many sentences are long'), $t('{share}% have more than {limit} words. The longest starts with “{start}”.')],
            'paragraphs.good' => [$t('Paragraphs are short'), ''],
            'paragraphs.long' => [$t('{number, plural, =1{A paragraph is} other{# paragraphs are}} long'), $t('Start a new paragraph for each thought, after {limit} words at most.')],
            'sections.good' => [$t('There are enough headings'), ''],
            'sections.long' => [$t('A long part of the text has no heading'), $t('It goes on for {words} words. A heading every 300 words or so helps people find their place.')],
            'passive.good' => [$t('Sentences say who does what'), ''],
            'passive.many' => [$t('Many sentences don’t say who does what'), $t('{share}% are passive, such as “the bike was repaired”. “We repaired the bike” is clearer.')],
            'transitions.good' => [$t('Sentences lead from one to the next'), ''],
            'transitions.few' => [$t('Few sentences lead from one to the next'), $t('{share}% have a word such as “{first}” or “{second}”. Aim for 30%.')],
            'openings.good' => [$t('Sentences start in different ways'), ''],
            'openings.same' => [$t('Three sentences in a row start with “{word}”'), $t('Start one of them another way.')],
            default => [$key, ''],
        };
    }
}
