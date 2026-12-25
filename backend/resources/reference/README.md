# HOMI's reference data

`reference.json` holds the cities and regions with their towns and districts, the first dollar rate, and the small
directories (WP-96, WP-97, DEC-155). `php artisan reference:load` writes it into the database; the deploy runs that.
Edit the file by hand, then run `php artisan test --compact tests/Feature/Reference`.

## Where the towns and districts come from

|                      |                                                                                                                                                                                |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Source               | The classifier of administrative-territorial units (SOATO), National Statistics Committee: <https://stat.uz/images/soato-20_04_2022.xlsx>, linked from its page of classifiers |
| Edition              | 2022-04-20, the newest file on that page on 2026-12-25                                                                                                                         |
| Licence              | CC BY 4.0, named in the footer of that page, which also asks for a link to www.stat.uz                                                                                         |
| What HOMI took       | the 163 districts and 31 cities of regional rank outside the city of Tashkent, 194 units; the city of Andijan is an entry of its own, so 193 stand in the regions              |
| Changes made by HOMI | codes, short names, English names, the order                                                                                                                                   |
| Centres of regions   | the coordinates of the regional capital in Wikidata (CC0), 4 decimals; `tashkent_region` keeps the centre it had                                                               |
| Compared with        | the names in Wikidata and OpenStreetMap; neither is the source of the list                                                                                                     |

## How a name and a code are made

- A region is an entry with `is_region: true`. Its towns come first, the capital before the others, then the districts
  by code. The city of Tashkent and the city of Andijan are entries of their own and stand in no region.
- A district has its plain name («Кибрай»). It is «Бекабадский район», `Bekobod tumani`, `Bekabad district` only where a
  town of the region or a city entry has the plain name, and for `ozbekiston_tumani`, whose plain name is the country's.
- The code is the Uzbek name in lower case without apostrophes, `_` for a space. A code belongs to one district of the
  whole file: the bot's query parser finds the region by it.
- Uzbek is written with `ʻ` (U+02BB) and `ʼ` (U+02BC). English follows the rows that were there before: vowels as in
  Russian, `q` as `k`, `x` as `kh`; a town with an established English name keeps it (Bukhara, Khiva, Termez).
  Exceptions: `Sharof Rashidov` and `Piskent` follow the Uzbek name, and the names in `-chirchiq` keep the `q` of the
  older row `Chirchiq`.
- A region has no price presets of its own, because none are known. The Mini App then offers the common ones; the bot
  offers the own amount and «Не важно» only.

Where the name is not the classifier's spelling: OpenStreetMap writes it this way, and so does Wikidata but for
`jalaquduq`:

| Code              | Classifier         | Here           |
| ----------------- | ------------------ | -------------- |
| `piskent`         | Pskent             | Piskent        |
| `marhamat`        | Marxamat           | Marhamat       |
| `shahrixon`       | Shaxrixon          | Shahrixon      |
| `toyloq`          | Tayloq, Тайлякский | Toyloq, Тайлак |
| `bagdod`          | Bogʻdod            | Bagʻdod        |
| `hazorasp`        | Xazorasp           | Hazorasp       |
| `ellikqala`       | Ellikkala          | Ellikqalʼa     |
| `jalaquduq`       | Жалакудукский      | Джалакудук     |
| `sharof_rashidov` | Шароф Рашидовский  | Шараф Рашидов  |
| `yangiobod`       | Янгиободский       | Янгиабад       |
| `bandixon`        | Бандихонский       | Бандихан       |
| `xovos`           | Хавасский          | Хаваст         |

## What changed after the edition

- **The Samarkand district** (`samarqand_tumani`) is in the file. The press reported on 2026-08-08 to 2026-08-10 that the
  Senate approved its abolition: a part goes to the city of Samarkand, the rest to the Taylak district. No text of the
  resolution and no date of entry into force was found (`UNVERIFIED`). It stays for now.
- **Yangi Toshkent** (`yangi_toshkent`) is not in the classifier. It stands among the districts of the city of Tashkent on
  the developer's decision of 2026-12-26, as OpenStreetMap has it. Its status is open: a decree of 2026-11-10 gives it a
  hokimiyat of its own, and the proposal on its administrative status is due in February 2027
  (<https://www.spot.uz/ru/2026/11/12/new-tashkent-admin>). No act that makes it a district of the city was found. Look
  again before the `native` driver is switched on: after that, searches and radars keep the code with its city. The
  Russian press writes «Новый Ташкент».
- The city of Namangan has districts of its own (Davlatobod, Yangi Namangan). They are not in the file: a listing has one
  district, and the city is it.
- No other new or abolished district was found. The state register that a Cabinet resolution of 2024 set up was not
  seen.
