import { useTranslations, type TranslationValues } from "next-intl";

export function RichText({ message, values }: { message: string; values?: TranslationValues }) {
  const t = useTranslations();
  return (
    <>
      {t.rich(message, { bot: "", ...values, b: (chunks) => <b>{chunks}</b>, br: () => <br /> })}
    </>
  );
}
