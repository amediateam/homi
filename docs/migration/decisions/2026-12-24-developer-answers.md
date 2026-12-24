# Developer's answers of 2026-12-24

Conventions: [`../README.md`](../README.md). The record of the question asked on 2026-12-24 after the security review of the
owner cabinet (WP-70, `docs/security/checklist.md`, finding C1a). The answer is quoted in Russian. It is a **decision of the
developer**, registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-135.

## Whether an operator's release takes the realtor mark off the owner's number (DEC-135)

Question (asked in Russian): when an operator gives a listing back to the feed, should the mark «риелтор» go from the owner's
number? The mark acts on every listing with that number.

Options:

- Take it off (recommended): otherwise three reports are enough to leave an owner a "realtor" for long, even when the operator
  found his listing in order.
- Leave it: the mark stays, and nothing can take it off one number; only the whole detector can be switched off, for everybody.

Answer: «метку «риелтор» снимать». Registered as **DEC-135**. Consequences:

- `owner:release` clears `author_marks.realtor_marked_at` of the listing's number and writes a `released` row of
  `vote_decisions`, whatever the listing was held for. The owner's label returns on every listing with the number, the legacy
  ones too, and his next publish is not held for the mark.
- The `agent` votes cast before the release count no more. New voters can mark the number again.
- It is less than the `votes:unmark` command that DEC-112 did not choose: there is no command of its own. When reports on legacy
  listings marked a number while no listing of the owner was held, `owner:hold` and `owner:release` of one of his listings take the
  mark off.
- The other signal of the realtor check stays: a number with three or more legacy listings is held at its publish (DEC-77).

## The questions before the launch (DEC-136 … DEC-152)

The developer asked for every open question, one at a time, with options («Сейчас задавай все вопросы по одному с вариантами
ответа. Давай закроем всё»), and then not to be asked the obvious ones («Зачем спрашиваешь такие очивидные вещи»). The answers
below are the developer's; what was decided without a question stands apart, under "Decided by the lead".

| # | Question | Answer | Recorded as | Still needs |
| - | -------- | ------ | ----------- | ----------- |
| 1 | Boundaries of cities and districts for the owner cabinet (Q-DATA-051) | OpenStreetMap, with the credit that the map already shows and the duty to hand the boundary file to whoever asks. «Подтверждаю (Рекомендую)» | DEC-136 | — |
| 2 | The currency a new user sees | US dollars. Amends ADR-0006, which said soums; the code was already built so. «Доллары (Рекомендую)» | DEC-137 | — |
| 3 | How many different numbers one person opens in a day | 30, then none until tomorrow; at 60 attempts the account is marked for the operator (`CONTACT_SOFT_LIMIT=30`, `CONTACT_HARD_LIMIT=60`). «30 и 60 (Рекомендую)». No measurement stands behind the figures; they are settings | DEC-138 | the values on the servers |
| 4 | What must work on the day of the launch | Everything of the plan: search, radars, the bot, the owner cabinet and the relay of requests to the legacy product (WP-87). «Все». Not the recommended option (search, radars and the bot first) | DEC-139 | the operator's answers for WP-87 |
| 5 | Who runs HOMI, and where the data stands | OOO HOMITECH, Uzbekistan, Tashkent. The servers stand outside Uzbekistan; the launch goes ahead as it is and the texts say so. «OOO HOMITECH, Узбекистан, Ташкент», «Запускаемся как есть», «на хостинг сейчас не смотри». The question named the localisation rule of the law ЗРУ-547 and that the risk is the owner's | DEC-140 | — |
| 6 | Who approves the privacy texts and says the last yes to the launch | The head of HOMITECH, who is the developer of the development track; no lawyer. «Руководитель HOMITECH», «Это я». Replaces the lawyer's signature in DEC-13, Q-SEC-021 and the gates that name it | DEC-141 | — (given the same day, below) |
| 7 | Where people write to support and about their data | An ordinary Telegram account, @homisupport. The support bot of WP-59 is built and stays off at the launch. «Обычный аккаунт Telegram» | DEC-142 | — |
| 8 | Who answers support, moderates owners' listings, walks the screens in Telegram and watches the first weeks | One person, the developer of the development track. «Только я» | DEC-143 | the numeric Telegram id, for the servers |
| 9 | The bots | Production @homiuzbot, staging @shaharbot. | DEC-144 | the tokens in the servers' `.env` |
| 10 | Encryption of the database link and of the backups, now that owners' numbers are stored | Stays without either (the decision of 2026-11-09). «Оставить как есть»; the risk was named: the database is on another host | DEC-145 | — |
| 11 | Who does the server work before the launch | The development track, with its AI assistant, production included; HOMI's own files and services only, a backup before a change of the production database. The first developer agreed, as the developer reports. «Все делаешь сам», «Согласен, доступ есть», «Всё сам, включая production» | DEC-146 | — |
| 12 | How changes reach production after the launch | Every merge goes to staging and production, by hand, as DEC-45 says. «Каждое слияние на оба». Not the recommended option (production by a release tag) | DEC-147 | — |
| 13 | Product analytics at the launch | PostHog, region EU, two projects (staging, production); the developer opens the account. «Да, открою в Европе (Рекомендую)» | DEC-148 | the two public keys |
| 14 | The texts | HOMI's own Russian texts are accepted as they are, the announcement too. The developer reads the Uzbek ones before the launch from one table; the English ones are read after it. «Принять как есть (Рекомендую)», «Узбекский прочитаю я (Рекомендую)» | DEC-149 | the Uzbek table; there the reader chooses between «makler» and «rieltor» |
| 15 | Unused packages, interface parts and `composer run dev` | Nothing is removed. «Ничего не удалять» | DEC-150 | — |
| 16 | Opening a real author's number on production to prove the contact | Allowed at any time; the number is written nowhere and nobody is called. «всегда можно» | DEC-151 | — |
| 17 | The launch date | None: the launch is declared when the checklist is green, and the day of the old bot's post is agreed then. «По готовности (Рекомендую)» | DEC-152 | — |

Two facts came with the answers. The request to the operator of the legacy product and its addendum about the owner cabinet were
sent; there is no answer yet, and one is promised for 2026-12-25 («Завтра обещали»). The developer also gave one word for the merges
of that night: #283, #284 and the branches written on 2026-12-24, each after a green CI, except `feat/wp-48-server-defaults`,
which waits for the soak on production.

**The approval of the privacy texts.** The head of HOMITECH read the Russian texts of the bot (`/privacy`) and of the landing's
privacy page, as the branch `fix/wp-70-privacy-texts` held them at `92ab443d`, and approved them the same evening, with the lead's
proposal that a person who asks about their data gets an answer within **10 days**: «Да, утверждаю, 10 дней подходит». The Uzbek
and English texts say the same; the Uzbek ones are still read with the rest of the Uzbek texts (DEC-149).

## Decided by the lead

Not asked, or asked only in part. Each can be reversed by the developer.

- The owner's consent line of the cabinet (`own.phoneKept`, DEC-87) needs no further approval: the question of DEC-149 named the
  owner cabinet's texts, they were accepted as they are, and DEC-141 replaced the lawyer it waited for.
- The head of HOMITECH (DEC-141) is also read as the product owner of WP-71: the approver of the flags that are on, and the incident lead.
- An own map file before the launch stays a condition, as [`../25-wave-1-plan.md`](../25-wave-1-plan.md) §3.8 says. It is not hosted yet.
- A second copy of the database backup and any copy of the photos: not asked, because hosting is not looked at now. An open risk.
- The launch does not wait for the post in the old bot. No official profiles are shown until there are some.
- The bot's rich card «Новый» is hidden until the pass on real devices; every card is classic at the launch.
- An operator's block of a user holds the user's listings; the unblock releases none. The reason of a hold is neutral in the API, and
  every owner number that is not public answers the same `404`. Links and @names in a seeker's message are hidden like phones.
- After an erasure an owner's block of the seeker is kept 30 days and the day's request count until midnight, under a keyed hash.
- A room gets no market verdict: it was compared with one-room flats.
- Meta ads stay off at the launch; the event of the first radar is `Lead`, and a click ties to an account for one day.
- The badge «ниже рынка» starts at 10 % below the median, the landing's bargains at 20 %; the product description now says so.
- No language model and no voice at the launch. The access logs of the web servers are kept 14 days, the action log at most 180.
