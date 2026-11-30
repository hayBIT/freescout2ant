<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Services\Assets;

/**
 * Nach einem Update muss der Browser die neuen Skripte laden: Die URL ändert
 * sich mit der Datei.
 */
class AssetsTest extends TestCase
{
    public function testUrlCarriesFileVersion(): void
    {
        $file = dirname(__DIR__, 2) . '/Public/js/suggestion.js';

        $this->assertSame(
            '/modules/ameisemodule/js/suggestion.js?v=' . filemtime($file),
            Assets::url('js/suggestion.js', '/modules/ameisemodule/')
        );
    }

    public function testMissingFileStillGivesUrl(): void
    {
        $this->assertSame('/m/js/gibt-es-nicht.js?v=0', Assets::url('js/gibt-es-nicht.js', '/m'));
    }
}
