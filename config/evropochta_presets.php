<?php

// Quick picks on /dostavka/evropochta for the most common small parcels.
// Box sizes come from config/evropochta_packaging.php; weight is a packed estimate the buyer can edit.
return [
    ['icon' => 'bell-alert', 'title' => 'Сигнализатор, датчик', 'note' => 'сигнализаторы загазованности, датчики, термостаты', 'box' => 'box-20-15-10', 'weight' => 0.5],
    ['icon' => 'chart-bar', 'title' => 'Счётчик газа или воды', 'note' => 'бытовые счётчики G1,6–G4 в заводской коробке', 'box' => 'box-24-24-20', 'weight' => 3],
    ['icon' => 'archive-box', 'title' => 'Несколько товаров', 'note' => 'общая коробка для заказа из нескольких позиций', 'box' => 'box-50-30-30', 'weight' => 8],
];
