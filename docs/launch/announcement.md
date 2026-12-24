# Announcement in the old bot (WP-71)

**The Russian text is approved (2026-12-24, DEC-149). The Uzbek one is still to be read, and no day is set.** The text that tells the users of the old bot where to go, and what HOMI asks of its operator. HOMI holds neither the old bot nor its token: the operator of legacy posts the message.

## 1. State

| Step | Who | Date |
|---|---|---|
| Russian text approved | head of HOMITECH (DEC-141, DEC-149) | 2026-12-24 |
| Uzbek text read and approved | the same person, before the launch, from one table beside the Russian | |
| English text read and approved | the same person, after the launch (DEC-149) | |
| Day and hour agreed | head of HOMITECH with the operator, once the checklist is green (DEC-152) | |
| Posted | operator | |

The day is open: it depends on the operator (`Q-SYS-009`). Neither the rest of [the checklist](checklist.md) nor the launch waits for the post.

The English text is read after the launch. If the post goes out before that, the go record says who let it go out unread, or it goes out in Russian and Uzbek only.

## 2. Placeholders

| Placeholder | What to put there |
|---|---|
| `<HOMI bot link>` | `https://t.me/homiuzbot?start=s_oldbot` (the production bot, DEC-144). Compare it with `TELEGRAM_BOT_USERNAME` on production and with the bot itself before sending. Keep `?start=s_oldbot` in all three languages |
| `<date>` | the last day of the old bot, **only if the operator has fixed one**. Otherwise leave the last line of the text out |

## 3. The texts

### Russian

> kvadro² переезжает и теперь называется HOMI.
>
> Поиск жилья продолжается в новом боте: <HOMI bot link>
> Там те же лента, карта, радары и избранное.
>
> Что сделать: откройте новый бот и нажмите «Старт». Радары и избранное не переносятся — настройте их заново, это
> пара минут.
>
> Этот бот работает до <date>.

### Uzbek

> kvadro² koʻchmoqda va endi HOMI deb ataladi.
>
> Uy-joy qidirish yangi botda davom etadi: <HOMI bot link>
> Unda oʻsha lenta, xarita, radarlar va sevimlilar bor.
>
> Nima qilish kerak: yangi botni oching va «Start» tugmasini bosing. Radarlar va sevimlilar koʻchirilmaydi — ularni
> qaytadan sozlang, bu bir necha daqiqa oladi.
>
> Bu bot <date> gacha ishlaydi.

### English

> kvadro² is moving and is now called HOMI.
>
> The housing search continues in a new bot: <HOMI bot link>
> It has the same feed, map, radars and favourites.
>
> What to do: open the new bot and press Start. Radars and favourites are not transferred — please set them up
> again; it takes a couple of minutes.
>
> This bot will keep working until <date>.

### What must be true on the day

- The launch is declared in [the go record](go-record.md).
- Radars are on. While `RADAR_CREATION_ENABLED` is off, the bot and the Mini App answer "soon", and the second paragraph is false.
- The text promises no transfer of data (DEC-40), no price and no closing date the operator has not given. Keep it so when you edit.

## 4. What is asked of the operator

Through the head of HOMITECH, at least a week ahead:

1. The day and the hour.
2. The audience: users who did not opt out of service news.
3. One repeat a week later.
4. For Wave 3: the closing of the old bot. It is the operator's own act, and the text does not promise it.

## 5. How arrivals are counted

Checked in the code on 2026-12-24, not on a server. `s_oldbot` **is attributed**:

- `backend/app/Telegram/DeepLinks/StartPayloadParser.php` reads it as an ordinary source tag: kind `source`, source `oldbot`.
- Each `/start` with it writes one row to `user_attributions` (`kind`, `source`, `raw_payload`, `touched_at`).

Limits:

- No command and no metric shows the number. Read it from the production database:

  ```sql
  select count(distinct user_id) from user_attributions where kind = 'source' and source = 'oldbot';
  ```

- The number holds every user who came by the link, also those who already used HOMI's bot. New are the users whose **first** row has this source.
- The event `bot_started` of the action log keeps only the kind, `source`. It does not say `oldbot`.
- A user who opens the bot by its name, without the link, is not counted.
