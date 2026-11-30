<?php

namespace Database\Seeders\Demo;

/**
 * Finds a real photo for a dish on the open web and hands back its bytes.
 *
 * Wikipedia first (nearly every dish has a page with a freely licensed photo,
 * and its REST API is stable and asks only for an honest User-Agent), then
 * TheMealDB's free test API, which carries a few hundred dishes with photos.
 * Nothing is invented: a dish nothing matches is reported and left without a
 * picture, never given a wrong one on purpose.
 *
 * Network only. This class writes nothing; the caller stores the bytes.
 */
class ProductImages
{
    private const UA = 'RestroOne-demo-images/1.0 (https://restroone.tech)';

    /** dish name => Wikipedia article titles to try, best first */
    public const TITLES = [
        'Paneer Tikka' => ['Paneer tikka'],
        'Hara Bhara Kebab' => ['Hara Bhara Kabab', 'Kebab'],
        'Crispy Corn' => ['Corn on the cob', 'Chaat'],
        'Chicken Tikka' => ['Chicken tikka'],
        'Chilli Chicken' => ['Chilli chicken', 'Chicken 65'],
        'Dal Makhani' => ['Dal makhani'],
        'Paneer Butter Masala' => ['Paneer butter masala', 'Paneer'],
        'Kadai Vegetable' => ['Karahi', 'Sabzi'],
        'Butter Chicken' => ['Butter chicken'],
        'Mutton Rogan Josh' => ['Rogan josh'],
        'Tandoori Roti' => ['Tandoori roti', 'Roti'],
        'Butter Naan' => ['Naan'],
        'Laccha Paratha' => ['Paratha'],
        'Veg Biryani' => ['Biryani'],
        'Chicken Biryani' => ['Hyderabadi biryani', 'Biryani'],
        'Jeera Rice' => ['Jeera rice', 'Basmati'],
        'Masala Dosa' => ['Masala dosa'],
        'Poha' => ['Poha', 'Flattened rice', 'Kanda Poha'],
        'Aloo Paratha' => ['Aloo paratha', 'Paratha'],
        'Masala Omelette' => ['Masala omelette', 'Omelette'],
        'Margherita Pizza' => ['Pizza Margherita'],
        'Farmhouse Pizza' => ['Pizza'],
        'Chicken Tikka Pizza' => ['Pizza'],
        'Gulab Jamun' => ['Gulab jamun'],
        'Gajar Halwa' => ['Gajar ka halwa'],
        'Masala Chai' => ['Masala chai'],
        'Filter Coffee' => ['Filter coffee'],
        'Sweet Lassi' => ['Lassi'],
        'Fresh Lime Soda' => ['Limeade', 'Lemonade'],
        'Bottled Water 1L' => ['Bottled water'],
        'Paneer Chilli' => ['Chilli paneer', 'Paneer'],
        'Veg Spring Roll' => ['Spring roll'],
        'Honey Chilli Potato' => ['Chilli potato', 'French fries'],
        'Dahi Ke Kebab' => ['Kebab'],
        'Tandoori Chicken' => ['Tandoori chicken'],
        'Chicken 65' => ['Chicken 65'],
        'Fish Finger' => ['Fish finger'],
        'Shahi Paneer' => ['Shahi paneer', 'Paneer'],
        'Malai Kofta' => ['Malai kofta', 'Kofta'],
        'Dal Tadka' => ['Dal', 'Tadka'],
        'Chole Masala' => ['Chana masala'],
        'Palak Paneer' => ['Palak paneer', 'Saag paneer'],
        'Mix Veg' => ['Mixed vegetable curry', 'Vegetable curry', 'Sabzi', 'Curry'],
        'Chicken Curry' => ['Chicken curry', 'Curry'],
        'Kadai Chicken' => ['Chicken karahi', 'Karahi'],
        'Egg Curry' => ['Egg curry'],
        'Garlic Naan' => ['Naan'],
        'Missi Roti' => ['Roti'],
        'Veg Pulao' => ['Pulao', 'Pilaf'],
        'Steamed Rice' => ['Steamed rice', 'Cooked rice'],
        'Idli Sambar' => ['Idli'],
        'Chole Bhature' => ['Chole bhature'],
        'Rasmalai' => ['Ras malai'],
        'Kheer' => ['Kheer'],
        'Brownie with Ice Cream' => ['Chocolate brownie', 'Brownie (chocolate squares)'],
        'Cappuccino' => ['Cappuccino'],
        'Mango Shake' => ['Milkshake', 'Mango'],
        'Masala Chaas' => ['Buttermilk', 'Chaas'],
        'Cold Coffee' => ['Iced coffee'],
        'Soft Drink 300ml' => ['Soft drink', 'Cola'],
        'Samosa (2 pcs)' => ['Samosa'],
        'Pav Bhaji' => ['Pav bhaji'],
        'Papdi Chaat' => ['Papri chaat', 'Chaat'],
        'Veg Burger' => ['Veggie burger', 'Hamburger'],
        'French Fries' => ['French fries'],
        'Veg Sandwich' => ['Sandwich'],
        'Tomato Soup' => ['Tomato soup'],
        'Hot & Sour Soup' => ['Hot and sour soup'],
        'Hakka Noodles' => ['Hakka noodles', 'Noodle'],
        'Veg Fried Rice' => ['Fried rice'],
        'Veg Manchurian' => ['Gobi Manchurian', 'Indian Chinese cuisine'],
    ];

    /**
     * @return array{bytes: string, ext: string, source: string}|null
     */
    public function find(string $name): ?array
    {
        $titles = self::TITLES[$name] ?? [$name];

        foreach ($titles as $title) {
            $url = $this->wikipediaImage($title);

            if ($url !== null && ($got = $this->download($url)) !== null) {
                return $got;
            }
        }

        $url = $this->mealDbImage($titles[0]);

        return $url !== null ? $this->download($url) : null;
    }

    private function wikipediaImage(string $title): ?string
    {
        $json = $this->get('https://en.wikipedia.org/api/rest_v1/page/summary/'.rawurlencode(str_replace(' ', '_', $title)));
        $data = $json ? json_decode($json, true) : null;
        $thumb = $data['thumbnail']['source'] ?? null;

        if (! is_string($thumb) || ! preg_match('/\.(jpe?g|png|webp)(\?|$)/i', $thumb)) {
            return null;
        }

        // The summary's thumbnail is small (320px); Wikimedia serves the
        // standard 960px step of the same file.
        return preg_replace('#/(\d+)px-#', '/960px-', $thumb, 1) ?: $thumb;
    }

    private function mealDbImage(string $term): ?string
    {
        $json = $this->get('https://www.themealdb.com/api/json/v1/1/search.php?s='.rawurlencode($term));
        $data = $json ? json_decode($json, true) : null;
        $url = $data['meals'][0]['strMealThumb'] ?? null;

        return is_string($url) ? $url : null;
    }

    /**
     * @return array{bytes: string, ext: string, source: string}|null
     */
    private function download(string $url): ?array
    {
        $bytes = $this->get($url);

        if ($bytes === null || strlen($bytes) < 4000 || strlen($bytes) > 3 * 1024 * 1024) {
            // A 960px step that is over 3 MB: try the file as first offered.
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        $ext = match ($info['mime'] ?? null) {
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', default => null,
        };

        if ($ext === null || ($info[0] ?? 0) < 200 || ($info[1] ?? 0) < 150) {
            return null;
        }

        return ['bytes' => $bytes, 'ext' => $ext, 'source' => $url];
    }

    private function get(string $url): ?string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'timeout' => 15, 'ignore_errors' => false,
            'header' => 'User-Agent: '.self::UA."\r\nAccept: */*\r\n",
        ]]);

        usleep(250000);
        $body = @file_get_contents($url, false, $ctx);

        return $body === false ? null : $body;
    }
}
