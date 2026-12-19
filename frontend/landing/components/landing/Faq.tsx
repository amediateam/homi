import { useTranslations } from "next-intl";

import { RichText } from "../RichText";

export function Faq({ botUsername }: { botUsername: string }) {
  const t = useTranslations("faq");
  return (
    <section className="landing-section faq" aria-labelledby="faq-title">
      <div className="landing-width">
        <h2 id="faq-title">{t("h2")}</h2>
        <div className="faq-columns">
          {[[0, 1, 2, 3, 4], [5, 6, 7, 8, 9]].map((column) => (
            <div key={column[0]}>
              {column.map((index) => (
                <details key={index} open={index === 0}>
                  <summary>{t(`q${index}`)}</summary>
                  <p><RichText message={`faq.a${index}`} values={{ bot: botUsername }} /></p>
                </details>
              ))}
            </div>
          ))}
        </div>
      </div>
    </section>
  );
}
