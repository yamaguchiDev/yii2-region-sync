<?php
// Скопируйте в config/regionsync-journal.php приложения и настройте для этого сайта.
return [
    'class' => \yamaguchi\regionsync\services\JournalImporter::class,
    'imageRoot' => '@app/web/images',
    'route' => 'news/site/view',
    'type' => 2,
    'nodeType' => 'news',
    'publish' => false, // новые статьи и адреса создаются выключенными
];
