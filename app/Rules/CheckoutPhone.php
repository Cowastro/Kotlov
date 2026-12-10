<?php

namespace App\Rules;

final class CheckoutPhone
{
    // Belarusian numbers with or without the country code, plus explicit international numbers.
    // Keep this compatible with both PCRE and the HTML pattern attribute.
    public const PATTERN = '(?:(?:\+?3[\x28\x29\s.\x2D]*7[\x28\x29\s.\x2D]*5[\x28\x29\s.\x2D]*|(?:8[\x28\x29\s.\x2D]*)?0[\x28\x29\s.\x2D]*)?\(?[1-4][\x28\x29\s.\x2D]*(?:[0-9][\x28\x29\s.\x2D]*){8}|\+(?!3[\x28\x29\s.\x2D]*7[\x28\x29\s.\x2D]*5)[1-9](?:[\x28\x29\s.\x2D]*[0-9]){6,14}[\x28\x29\s.\x2D]*)';

    public const REGEX = '/^'.self::PATTERN.'$/uD';

    public const MESSAGE = 'Введите полный номер телефона, например +375 (29) 123-45-67.';
}
