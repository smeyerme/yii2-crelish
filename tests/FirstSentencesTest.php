<?php

/**
 * CrelishBaseHelper::firstSentences — teaser excerpts from rich text.
 *
 * German capitalises nouns, so "4. Dezember" or "30. Internationale" put an
 * uppercase letter after a period: a number followed by a period is an
 * ordinal or a date, never the end of a sentence.
 *
 * Run with:  php tests/FirstSentencesTest.php
 */

declare(strict_types=1);

require __DIR__ . '/shortlink/bootstrap.php';

use giantbits\crelish\components\CrelishBaseHelper as H;

echo "\nDates and ordinals do not end a sentence\n";
check('date inside a sentence',
    'Das 30. Internationale Holzbau-Forum (IHF) findet vom 2. bis 4. Dezember 2026 im Congress Innsbruck statt. Zweiter Satz.',
    H::firstSentences('<p>Das <strong>30. Internationale Holzbau-Forum (IHF)</strong> findet vom <strong>2. bis 4. Dezember 2026</strong> im Congress Innsbruck statt. Zweiter Satz. Dritter Satz.</p>', 2, 300));
check('two sentences, the first with a date',
    'Am 17. Februar beginnt die Tagung. Sie dauert zwei Tage.',
    H::firstSentences('Am 17. Februar beginnt die Tagung. Sie dauert zwei Tage. Mehr folgt.', 2, 220));
check('ordinal at the start',
    '8. Internationale Fachtagung in Bad Wörishofen.',
    H::firstSentences('8. Internationale Fachtagung in Bad Wörishofen. Weiterer Text hier.', 1, 220));

echo "\nPlain sentence ends still split\n";
check('ordinary sentences', 'Erster Satz. Zweiter Satz.', H::firstSentences('Erster Satz. Zweiter Satz. Dritter Satz.', 2, 220));
check('question and exclamation', 'Wirklich?! Ja.', H::firstSentences('Wirklich?! Ja. Nein.', 2, 220));
check('lowercase after abbreviation stays', 'Das ist z.B. später so. Danach.', H::firstSentences('Das ist z.B. später so. Danach. Ende.', 2, 220));

shortLinkDone();
