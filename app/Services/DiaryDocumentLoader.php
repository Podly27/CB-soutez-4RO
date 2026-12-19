<?php

namespace App\Services;

use DiDom\Document;

class DiaryDocumentLoader
{
    public function load(string $url, string $encoding = 'UTF-8'): Document
    {
        return new Document($url, true, $encoding);
    }
}
