# BaissePrix OSM export (France)

Еженедельная выгрузка из OpenStreetMap для [карты магазинов](https://baisseprix.fr/magasins/) сайта BaissePrix: магазины французских сетей
(список — `chains.json`), торговые центры и ориентиры (вокзалы, автовокзалы, рынки, мэрии, больницы, почта, церкви, музеи).

Раз в неделю, в субботу вечером (запасной запуск — во вторник), GitHub Actions скачивает выгрузку Франции с [Geofabrik](https://download.geofabrik.de/europe/france.html),
отбирает нужные объекты утилитой [osmium](https://osmcode.org/osmium-tool/), обрезает по границе метрополии с Корсикой (регионы admin_level=4),
`build.php` пишет файлы в формате ответа Overpass API (`food.json`, `other.json`, `places.json`, `meta.json`) и публикует их на GitHub Pages.
Магазинам без номера дома дописывается адрес здания.

Если объектов подозрительно мало (продуктовых меньше 4000 или прочих меньше 2500), выгрузка не публикуется и на Pages остаются прежние файлы.

Список сетей меняется в коде сайта: `app/Stores/Import/Seed.php` → `php docs/osm-export-fr/chains.php` → `chains.json` сюда.
В `meta.json` поле `missed` — самые частые бренды вне списка.

Данные © участники [OpenStreetMap](https://www.openstreetmap.org/copyright), лицензия ODbL.
