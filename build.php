<?php

/*
 Постобработка выгрузки OpenStreetMap для карты магазинов baisseprix.fr (запускается в GitHub Actions).
 Копия build.php из aeronavtik/tieferpreis-at-osm (Австрия) с границей метрополии Франции (20.12.2026).

 php build.php border border.geojson border-fr.geojson
     Из полигонов регионов (admin_level=4, ISO3166-2=FR-…), выгруженных osmium, собирает метрополию с Корсикой одним
     мультиполигоном — для osmium extract. Граница всей Франции (ISO3166-1=FR) не годится: в неё входят заморские
     территории, которых нет в выгрузке Geofabrik, и osmium не может собрать такой полигон.

 php build.php features filtered.geojsonseq out/
     Делит объекты на группы и пишет файлы в том же виде, что ответ Overpass API
     ({"osm3s":{...},"elements":[{type,id,lat,lon,tags}]}), чтобы плагин разбирал их тем же кодом:
       food.json   — продуктовые магазины, напитки и торговые центры
       other.json  — дрогерии и промтовары (и то и другое — только сети из chains.json)
       places.json — ориентиры для блока «Comment s'y rendre» (только с названием)
       meta.json   — время выгрузки и число объектов

 php build.php addresses addr.geojsonseq out/
     После features: точкам из food.json и other.json без номера дома дописывает адрес (addr:*) здания, внутри которого
     они стоят, а если такого нет — ближайшей адресной точки не дальше 30 м. В OSM магазин часто — точка
     без адреса внутри здания с адресом.

 PLACES=towns.geojsonseq php build.php towns communes.geojsonseq out/
     После addresses: точкам без addr:city дописывает коммуну (admin_level=8), в которой они стоят, а вне границ —
     ближайший населённый пункт (place=city/town/village) из файла PLACES.
*/

if ($argc < 4) {
    fwrite(STDERR, "Usage: php build.php border|features <input> <output>\n");
    exit(1);
}

[, $mode, $input, $output] = $argv;

if ($mode === 'border') {
    $data = json_decode(file_get_contents($input), true);
    $polys = [];
    $names = [];
    foreach (isset($data['features']) ? $data['features'] : [] as $f) {
        $p = isset($f['properties']) ? $f['properties'] : [];
        $type = isset($f['geometry']['type']) ? $f['geometry']['type'] : '';
        $code = isset($p['ISO3166-2']) ? $p['ISO3166-2'] : '';
        // Только регионы (FR-IDF, FR-ARA…, Корсика FR-20R): департаменты (FR-75C, FR-2A…) тоже приходят с ISO3166-2,
        // а перекрывающиеся полигоны в одном мультиполигоне osmium считает дырами — от Франции оставалось 38 объектов (20.12.2026)
        $level = isset($p['admin_level']) ? (string) $p['admin_level'] : '';
        if (! preg_match('/^FR-([A-Z]{3}|20R)$/', $code) or $level !== '4' or (isset($p['boundary']) and $p['boundary'] !== 'administrative')) {
            continue;
        }
        if ($type === 'Polygon') {
            $polys[] = $f['geometry']['coordinates'];
        } elseif ($type === 'MultiPolygon') {
            foreach ($f['geometry']['coordinates'] as $poly) {
                $polys[] = $poly;
            }
        } else {
            continue;
        }
        $names[$code] = true;
    }
    // 13 регионов метрополии с Корсикой; заморские в выгрузке Geofabrik не собираются
    if (count($names) !== 13) {
        fwrite(STDERR, 'Regions of France: only '.count($names).' ('.implode(', ', array_keys($names)).")\n");
        exit(1);
    }
    file_put_contents($output, json_encode(['type' => 'Feature', 'properties' => new stdClass, 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => $polys]]));
    echo 'Border of France: '.count($names).' regions ('.implode(', ', array_keys($names)).'), '.count($polys)." polygons\n";
    exit(0);
}

if (! in_array($mode, ['features', 'addresses', 'towns'], true)) {
    fwrite(STDERR, "Unknown mode {$mode}\n");
    exit(1);
}

// Теги, которые нужны плагину; остальные отбрасываются, чтобы файлы были меньше
$keep = ['name', 'name:fr', 'brand', 'brand:wikidata', 'shop', 'amenity', 'railway', 'tourism', 'addr:street', 'addr:housenumber', 'addr:city', 'addr:place', 'addr:postcode', 'opening_hours', 'phone', 'contact:phone', 'website', 'contact:website'];

$food = ['supermarket', 'convenience', 'wholesale', 'general', 'department_store', 'mall', 'beverages', 'frozen_food', 'chocolate', 'confectionery', 'greengrocer'];
$goods = ['chemist', 'perfumery', 'cosmetics', 'doityourself', 'hardware', 'furniture', 'variety_store', 'houseware', 'garden_centre', 'interior_decoration', 'household_linen', 'bed', 'kitchen', 'trade',
    'clothes', 'fashion', 'shoes', 'electronics', 'computer', 'appliance', 'hifi', 'pet', 'stationery', 'sports', 'outdoor', 'coffee', 'gift', 'discount', 'car_parts', 'car_repair', 'tyres', 'books', 'toys', 'agrarian', 'art', 'craft'];
// Магазинов во Франции сотни тысяч: в выгрузку идут только сети карты (chains.json пишет chains.php из app/Stores/Import/Seed.php)
$chains = json_decode(file_get_contents(__DIR__.'/chains.json'), true);
function is_chain($t, $chains)
{
    if (isset($t['brand:wikidata']) and in_array(trim($t['brand:wikidata']), $chains['wikidata'], true)) {
        return true;
    }
    foreach (['brand', 'name'] as $k) {
        if (isset($t[$k]) and preg_match($chains['re'], trim($t[$k]))) {
            return true;
        }
    }

    return false;
}
$places = ['bus_station', 'townhall', 'marketplace', 'hospital', 'post_office', 'place_of_worship'];

// Средняя точка набора координат [lng, lat]
function center_of($coords)
{
    $n = count($coords);
    if (! $n) {
        return null;
    }
    // У замкнутого контура последняя точка повторяет первую
    if ($n > 1 and $coords[0] == $coords[$n - 1]) {
        array_pop($coords);
        $n--;
    }
    $lng = 0;
    $lat = 0;
    foreach ($coords as $c) {
        $lng += $c[0];
        $lat += $c[1];
    }

    return [$lat / $n, $lng / $n];
}

function geometry_center($g)
{
    switch (isset($g['type']) ? $g['type'] : '') {
        case 'Point': return [$g['coordinates'][1], $g['coordinates'][0]];
        case 'LineString': return center_of($g['coordinates']);
        case 'Polygon': return center_of($g['coordinates'][0]);
        case 'MultiPolygon':
            // Внешний контур самой большой части
            $best = [];
            foreach ($g['coordinates'] as $poly) {
                if (count($poly[0]) > count($best)) {
                    $best = $poly[0];
                }
            }

            return center_of($best);
    }

    return null;
}

// Расстояние в метрах между двумя точками (на масштабе десятков метров плоское приближение точное)
function meters($lat1, $lng1, $lat2, $lng2)
{
    $x = ($lng2 - $lng1) * cos(deg2rad(($lat1 + $lat2) / 2));
    $y = $lat2 - $lat1;

    return sqrt($x * $x + $y * $y) * 111320;
}

// Точка внутри контура [[lng, lat], ...] (чётность пересечений луча)
function in_ring($lng, $lat, $ring)
{
    $in = false;
    $n = count($ring);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $yi = $ring[$i][1];
        $yj = $ring[$j][1];
        if (($yi > $lat) !== ($yj > $lat) and $lng < ($ring[$j][0] - $ring[$i][0]) * ($lat - $yi) / ($yj - $yi) + $ring[$i][0]) {
            $in = ! $in;
        }
    }

    return $in;
}

// Точка внутри многоугольника [внешний контур, дыры...]: во дворе-колодце квартала адрес здания не подходит
function in_polygon($lng, $lat, $poly)
{
    if (! in_ring($lng, $lat, $poly[0])) {
        return false;
    }
    for ($k = 1; $k < count($poly); $k++) {
        if (in_ring($lng, $lat, $poly[$k])) {
            return false;
        }
    }

    return true;
}

if ($mode === 'towns') {
    // Во Франции у многих магазинов в OSM нет addr:city (а часто и всего адреса). Город — коммуна (admin_level=8), в границах
    // которой стоит точка; вне всех границ (у берега, на краю выгрузки) — ближайший населённый пункт place=city/town/village
    // из файла в переменной PLACES (город «тянет» дальше деревни: расстояние делится на вес, предел — 4 км веса 1).
    // По одному ближайшему пункту окраины больших городов уходили соседям: у Парижа оставалось 1064 магазина из ~1400.
    $dir = rtrim($output, '/');
    $cell = 0.05;
    $data = [];
    $grid = [];
    $need = 0;
    foreach (['food', 'other'] as $set) {
        $data[$set] = json_decode(file_get_contents("{$dir}/{$set}.json"), true);
        foreach ($data[$set]['elements'] as $i => $el) {
            if (isset($el['tags']['addr:city']) and trim($el['tags']['addr:city']) !== '') {
                continue;
            }
            $grid[(int) floor($el['lon'] / $cell).':'.(int) floor($el['lat'] / $cell)][] = [$set, $i, $el['lat'], $el['lon']];
            $need++;
        }
    }

    // 1. Коммуны: поток полигонов osmium
    $found = [];
    $communes = 0;
    $fh = fopen($input, 'r');
    while (($line = fgets($fh)) !== false) {
        $line = trim($line, "\x1e \t\r\n");
        if ($line === '') {
            continue;
        }
        $f = json_decode($line, true);
        $t = isset($f['properties']) ? $f['properties'] : [];
        $name = isset($t['name:fr']) ? $t['name:fr'] : (isset($t['name']) ? $t['name'] : '');
        $g = isset($f['geometry']) ? $f['geometry'] : [];
        $type = isset($g['type']) ? $g['type'] : '';
        if (! isset($t['admin_level']) or (string) $t['admin_level'] !== '8' or trim($name) === '' or ! in_array($type, ['Polygon', 'MultiPolygon'], true)) {
            continue;
        }
        $communes++;
        $polys = $type === 'Polygon' ? [$g['coordinates']] : $g['coordinates'];
        foreach ($polys as $poly) {
            $minLat = $minLng = 999;
            $maxLat = $maxLng = -999;
            foreach ($poly[0] as $c) {
                $minLng = min($minLng, $c[0]);
                $maxLng = max($maxLng, $c[0]);
                $minLat = min($minLat, $c[1]);
                $maxLat = max($maxLat, $c[1]);
            }
            for ($x = (int) floor($minLng / $cell); $x <= (int) floor($maxLng / $cell); $x++) {
                for ($y = (int) floor($minLat / $cell); $y <= (int) floor($maxLat / $cell); $y++) {
                    foreach (isset($grid["{$x}:{$y}"]) ? $grid["{$x}:{$y}"] : [] as $p) {
                        $key = $p[0].':'.$p[1];
                        if (isset($found[$key]) or $p[2] < $minLat or $p[2] > $maxLat or $p[3] < $minLng or $p[3] > $maxLng) {
                            continue;
                        }
                        if (in_polygon($p[3], $p[2], $poly)) {
                            $found[$key] = trim($name);
                        }
                    }
                }
            }
        }
    }
    fclose($fh);
    $byCommune = count($found);

    // 2. Остальные — ближайший населённый пункт
    $places = 0;
    $byPlace = 0;
    $file = getenv('PLACES') ?: '';
    if ($file !== '' and is_file($file)) {
        $weight = ['city' => 3.0, 'town' => 1.5, 'village' => 1.0];
        $pc = 0.1;
        $pg = [];
        $fh = fopen($file, 'r');
        while (($line = fgets($fh)) !== false) {
            $line = trim($line, "\x1e \t\r\n");
            if ($line === '') {
                continue;
            }
            $f = json_decode($line, true);
            $t = isset($f['properties']) ? $f['properties'] : [];
            $kind = isset($t['place']) ? $t['place'] : '';
            $name = isset($t['name:fr']) ? $t['name:fr'] : (isset($t['name']) ? $t['name'] : '');
            if (! isset($weight[$kind]) or trim($name) === '' or (isset($f['geometry']['type']) and $f['geometry']['type'] !== 'Point')) {
                continue;
            }
            [$lng, $lat] = $f['geometry']['coordinates'];
            $pg[(int) floor($lng / $pc).':'.(int) floor($lat / $pc)][] = [$lat, $lng, trim($name), $weight[$kind]];
            $places++;
        }
        fclose($fh);
        foreach ($grid as $list) {
            foreach ($list as $p) {
                $key = $p[0].':'.$p[1];
                if (isset($found[$key])) {
                    continue;
                }
                $cx = (int) floor($p[3] / $pc);
                $cy = (int) floor($p[2] / $pc);
                $best = null;
                $score = 4000;
                for ($x = $cx - 1; $x <= $cx + 1; $x++) {
                    for ($y = $cy - 1; $y <= $cy + 1; $y++) {
                        foreach (isset($pg["{$x}:{$y}"]) ? $pg["{$x}:{$y}"] : [] as $q) {
                            $s = meters($p[2], $p[3], $q[0], $q[1]) / $q[3];
                            if ($s < $score) {
                                $score = $s;
                                $best = $q[2];
                            }
                        }
                    }
                }
                if ($best !== null) {
                    $found[$key] = $best;
                    $byPlace++;
                }
            }
        }
    }

    foreach ($found as $key => $city) {
        [$set, $i] = explode(':', $key);
        $data[$set]['elements'][(int) $i]['tags']['addr:city'] = $city;
    }
    foreach ($data as $set => $d) {
        file_put_contents("{$dir}/{$set}.json", json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $meta = json_decode(file_get_contents("{$dir}/meta.json"), true);
    $meta['towns'] = ['communes' => $communes, 'places' => $places, 'without_city' => $need, 'by_commune' => $byCommune, 'by_place' => $byPlace];
    file_put_contents("{$dir}/meta.json", json_encode($meta, JSON_UNESCAPED_SLASHES));

    echo "Read {$communes} communes and {$places} settlements; {$need} points without a city: {$byCommune} by commune, {$byPlace} by nearest settlement\n";
    exit(0);
}

if ($mode === 'addresses') {
    $dir = rtrim($output, '/');
    $cell = 0.002;     // ячейка сетки: ~220 м по широте, ~135 м по долготе
    $maxDist = 30;     // адресная точка дальше 30 м — уже чужой дом
    $addrKeys = ['addr:street', 'addr:place', 'addr:housenumber', 'addr:city', 'addr:postcode'];

    // Точки без номера дома — в сетку
    $data = [];
    $grid = [];
    $need = 0;
    foreach (['food', 'other'] as $set) {
        $data[$set] = json_decode(file_get_contents("{$dir}/{$set}.json"), true);
        foreach ($data[$set]['elements'] as $i => $el) {
            if (isset($el['tags']['addr:housenumber'])) {
                continue;
            }
            $grid[(int) floor($el['lon'] / $cell).':'.(int) floor($el['lat'] / $cell)][] = [$set, $i, $el['lat'], $el['lon']];
            $need++;
        }
    }

    // Лучший адрес для каждой точки: [ранг (0 — здание вокруг, 1 — адресная точка рядом), площадь здания или расстояние, теги]
    $best = [];
    $offer = function ($key, $rank, $score, $addr) use (&$best) {
        if (! isset($best[$key]) or $rank < $best[$key][0] or ($rank === $best[$key][0] and $score < $best[$key][1])) {
            $best[$key] = [$rank, $score, $addr];
        }
    };

    $lines = 0;
    $fh = fopen($input, 'r');
    while (($line = fgets($fh)) !== false) {
        $line = trim($line, "\x1e \t\r\n");
        if ($line === '') {
            continue;
        }
        $lines++;
        $f = json_decode($line, true);
        $t = isset($f['properties']) ? $f['properties'] : [];
        if (empty($t['addr:housenumber']) or (empty($t['addr:street']) and empty($t['addr:place']))) {
            continue;
        }
        $addr = [];
        foreach ($addrKeys as $k) {
            if (isset($t[$k]) and trim((string) $t[$k]) !== '') {
                $addr[$k] = trim((string) $t[$k]);
            }
        }

        $g = isset($f['geometry']) ? $f['geometry'] : [];
        $type = isset($g['type']) ? $g['type'] : '';

        if ($type === 'Point') {
            [$lng, $lat] = $g['coordinates'];
            $cx = (int) floor($lng / $cell);
            $cy = (int) floor($lat / $cell);
            for ($x = $cx - 1; $x <= $cx + 1; $x++) {
                for ($y = $cy - 1; $y <= $cy + 1; $y++) {
                    foreach (isset($grid["{$x}:{$y}"]) ? $grid["{$x}:{$y}"] : [] as $p) {
                        $d = meters($lat, $lng, $p[2], $p[3]);
                        if ($d <= $maxDist) {
                            $offer($p[0].':'.$p[1], 1, $d, $addr);
                        }
                    }
                }
            }
        } elseif ($type === 'Polygon' or $type === 'MultiPolygon') {
            $polys = $type === 'Polygon' ? [$g['coordinates']] : $g['coordinates'];
            $minLat = $minLng = 999;
            $maxLat = $maxLng = -999;
            foreach ($polys as $poly) {
                foreach ($poly[0] as $c) {
                    $minLng = min($minLng, $c[0]);
                    $maxLng = max($maxLng, $c[0]);
                    $minLat = min($minLat, $c[1]);
                    $maxLat = max($maxLat, $c[1]);
                }
            }
            // Больше ~1 км — не здание (территория завода, кампус): её адрес магазину внутри не подходит
            if ($maxLat - $minLat > 0.01 or $maxLng - $minLng > 0.015) {
                continue;
            }
            $area = ($maxLat - $minLat) * ($maxLng - $minLng);
            for ($x = (int) floor($minLng / $cell); $x <= (int) floor($maxLng / $cell); $x++) {
                for ($y = (int) floor($minLat / $cell); $y <= (int) floor($maxLat / $cell); $y++) {
                    foreach (isset($grid["{$x}:{$y}"]) ? $grid["{$x}:{$y}"] : [] as $p) {
                        if ($p[2] < $minLat or $p[2] > $maxLat or $p[3] < $minLng or $p[3] > $maxLng) {
                            continue;
                        }
                        foreach ($polys as $poly) {
                            if (in_polygon($p[3], $p[2], $poly)) {
                                $offer($p[0].':'.$p[1], 0, $area, $addr);
                                break;
                            }
                        }
                    }
                }
            }
        }
    }
    fclose($fh);

    // Дописываем только недостающие теги; если своя улица, место или город точки расходятся с адресом — адрес не тот
    $filled = ['building' => 0, 'nearby' => 0];
    foreach ($best as $key => $b) {
        [$set, $i] = explode(':', $key);
        $tags = $data[$set]['elements'][(int) $i]['tags'];
        $a = $b[2];
        $conflict = false;
        foreach (['addr:street', 'addr:place', 'addr:city'] as $k) {
            if (isset($tags[$k]) and isset($a[$k]) and mb_strtolower($tags[$k]) !== mb_strtolower($a[$k])) {
                $conflict = true;
            }
        }
        // Своя улица есть, а у адреса улицы нет (адрес по месту) — номер дома от другой системы адресов
        if (isset($tags['addr:street']) and ! isset($a['addr:street'])) {
            $conflict = true;
        }
        if ($conflict) {
            continue;
        }
        foreach ($a as $k => $v) {
            if (! isset($tags[$k])) {
                $tags[$k] = $v;
            }
        }
        $data[$set]['elements'][(int) $i]['tags'] = $tags;
        $filled[$b[0] ? 'nearby' : 'building']++;
    }

    foreach ($data as $set => $d) {
        file_put_contents("{$dir}/{$set}.json", json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $meta = json_decode(file_get_contents("{$dir}/meta.json"), true);
    $meta['addresses'] = ['without_number' => $need, 'from_building' => $filled['building'], 'from_nearby' => $filled['nearby']];
    file_put_contents("{$dir}/meta.json", json_encode($meta, JSON_UNESCAPED_SLASHES));

    echo "Read {$lines} address features; {$need} points without a house number: {$filled['building']} got the building address, {$filled['nearby']} a nearby address\n";
    exit(0);
}

$out = ['food' => [], 'other' => [], 'places' => []];
$seen = [];
$lines = 0;
$missed = [];   // бренды вне списка сетей: в meta.json, чтобы замечать новые крупные сети

$fh = fopen($input, 'r');
while (($line = fgets($fh)) !== false) {
    $line = trim($line, "\x1e \t\r\n");
    if ($line === '') {
        continue;
    }
    $lines++;

    $f = json_decode($line, true);
    if (! is_array($f) or empty($f['id'])) {
        continue;
    }

    $t = isset($f['properties']) ? $f['properties'] : [];
    $shop = isset($t['shop']) ? $t['shop'] : '';
    $amenity = isset($t['amenity']) ? $t['amenity'] : '';
    $named = isset($t['name']) && trim($t['name']) !== '';

    // Узлы-входы и прочие объекты, попавшие в выгрузку как части зданий, отбрасываются: группа определяется по тегам
    if (in_array($shop, $food, true) or in_array($shop, $goods, true)) {
        if ($shop === 'mall' ? ! $named : ! is_chain($t, $chains)) {
            if ($shop !== 'mall' and isset($t['brand'])) {
                $missed[$t['brand']] = (isset($missed[$t['brand']]) ? $missed[$t['brand']] : 0) + 1;
            }

            continue;
        }
        $set = in_array($shop, $food, true) ? 'food' : 'other';
    } elseif ($named and (isset($t['railway']) and in_array($t['railway'], ['station', 'halt'], true) or in_array($amenity, $places, true) or (isset($t['tourism']) and $t['tourism'] === 'museum'))) {
        $set = 'places';
    } else {
        continue;
    }

    // id osmium: n123 / w123 / r123 (у мультиполигонов — тоже r)
    $id = (string) $f['id'];
    $types = ['n' => 'node', 'w' => 'way', 'r' => 'relation', 'a' => 'way'];
    $prefix = $id[0];
    if (! isset($types[$prefix]) or ! ctype_digit(substr($id, 1))) {
        continue;
    }
    // Полигон osmium (a) — это линия с удвоенным номером или мультиполигон с номером 2n + 1: без пересчёта контур здания попадал
    // в файл дважды, второй раз — с чужим номером
    if ($prefix === 'a') {
        $area = (int) substr($id, 1);
        $prefix = $area % 2 ? 'r' : 'w';
        $id = $prefix.intdiv($area, 2);
    }
    if (isset($seen[$set][$id])) {
        continue;
    }
    $seen[$set][$id] = true;

    $c = geometry_center(isset($f['geometry']) ? $f['geometry'] : []);
    if (! $c) {
        continue;
    }

    $tags = [];
    foreach ($keep as $k) {
        if (isset($t[$k]) and $t[$k] !== '') {
            $tags[$k] = (string) $t[$k];
        }
    }

    $out[$set][] = ['type' => $types[$prefix], 'id' => (int) substr($id, 1), 'lat' => round($c[0], 7), 'lon' => round($c[1], 7), 'tags' => $tags];
}
fclose($fh);

$stamp = getenv('OSM_TIMESTAMP') ? trim(getenv('OSM_TIMESTAMP')) : '';
$generated = gmdate('Y-m-d\TH:i:s\Z');
$counts = [];

arsort($missed);
foreach ($out as $set => $elements) {
    $counts[$set] = count($elements);
    file_put_contents(rtrim($output, '/')."/{$set}.json", json_encode([
        'generator' => 'BaissePrix OSM export',
        'osm3s' => ['timestamp_osm_base' => $stamp, 'copyright' => 'The data included in this document is from www.openstreetmap.org. The data is made available under ODbL.'],
        'elements' => $elements,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

file_put_contents(rtrim($output, '/').'/meta.json', json_encode(['generated' => $generated, 'osm_timestamp' => $stamp, 'counts' => $counts, 'missed' => array_slice($missed, 0, 60, true), 'license' => '© OpenStreetMap contributors, ODbL'], JSON_UNESCAPED_SLASHES));

echo "Read {$lines} features: food {$counts['food']}, other {$counts['other']}, places {$counts['places']}\n";

// Выгрузка подозрительно мала — не публиковать (плагин продолжит пользоваться предыдущей)
if ($counts['food'] < 4000 or $counts['other'] < 2500) {
    fwrite(STDERR, "Too few objects, export rejected\n");
    exit(1);
}
