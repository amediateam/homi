# Developer's answers of 2026-12-25

Conventions: [`../README.md`](../README.md). The record of one question, asked after the owner cabinet's review left a sentence
owed in the privacy texts ([`../../legal/privacy-facts.md`](../../legal/privacy-facts.md), section 2, row 23). The answer is quoted
in Russian. It is a **decision of the developer**, who approves the privacy texts as the head of OOO HOMITECH (DEC-141),
registered in [`../24-three-wave-strategy.md`](../24-three-wave-strategy.md) §8.1 as DEC-153.

## The fingerprint of an owner's number after his erasure (DEC-153)

Question (asked in Russian): when other users marked an owner's number as a realtor's or blocked him as an author, a keyed
fingerprint of the number stays after his data is erased. The approved texts did not say so. Add this paragraph?

> «Если вы размещали объявление и другие пользователи отметили ваш номер как номер риелтора или заблокировали вас как автора, после удаления ваших данных у нас остаётся отпечаток номера с секретным ключом: рядом с их отметками, пока существуют их аккаунты, а у самой пометки «риелтор» — до трёх лет. С вашим аккаунтом он не связан».

Options:

1. Yes, add this text (recommended).
2. Yes, in other words.
3. Do not keep the fingerprint: a realtor could then erase his data and come back as an "owner".

Answer: «1». Registered as **DEC-153**. Consequences:

- The paragraph stands word for word in the Russian text of the bot (`bot.privacy.text`) and of the landing (`numberMarks`). The
  Uzbek and English ones say the same and are drafts, as the rest of both languages (DEC-149).
- The code kept more than the paragraph says: it stored the fingerprint with every report on a listing, though only a report «Это
  риелтор» counts per author. Since this change the other reports store none (decided by the lead: no question was needed to keep
  less).
- `OWNER_CABINET_ENABLED` no longer waits for this sentence.
