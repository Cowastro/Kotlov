<?php

namespace Tests\Unit;

use App\Console\Commands\Photos21vekCommand;
use PHPUnit\Framework\TestCase;

class Photos21vekGalleryTest extends TestCase
{
    public function test_takes_only_the_items_own_gallery_folder(): void
    {
        $html = '<img src="https://cdn21vek.by/imgproxy/large/plain/img/galleries/10315/753/10315753_acb5.jpg">'
            .'<img src="https://cdn21vek.by/imgproxy/preview_s/plain/img/galleries/10315/753/10315753_acb5.jpg">'
            .'<img src="https://cdn21vek.by/img/galleries/10315/753/8220l370_tenko_10315753_75ce.png">'
            .'<img src="https://cdn21vek.by/imgproxy/preview_s/plain/img/galleries/10315/767/10315767_acb5.jpg">';

        $this->assertSame([
            'https://cdn21vek.by/img/galleries/10315/753/10315753_acb5.jpg',
            'https://cdn21vek.by/img/galleries/10315/753/8220l370_tenko_10315753_75ce.png',
        ], Photos21vekCommand::galleryPhotos($html, 'https://www.21vek.by/heating_equipment_accessories/8220l370_innowarm_10315753.html'));
    }
}
