'use dom';

import type { DOMProps } from 'expo/dom';
import type { MouseEvent } from 'react';

type Props = {
  html: string;
  textColor: string;
  linkColor: string;
  fontScale: number;
  onOpenLink: (href: string) => Promise<void>;
  dom?: DOMProps;
};

/** Renders the admin-written terms HTML (Filament RichEditor) in a WebView, so every tag it emits displays like in the admin panel. */
export default function TermsHtml({ html, textColor, linkColor, fontScale, onOpenLink }: Props) {
  const onClick = (event: MouseEvent<HTMLDivElement>) => {
    const link = (event.target as HTMLElement).closest('a');
    if (!link) return;
    event.preventDefault();
    void onOpenLink(link.href);
  };

  return (
    <>
      <style>{`
        body { margin: 0; background: transparent; }
        .terms { display: flow-root; color: ${textColor}; font: ${16 * fontScale}px/1.5 -apple-system, system-ui, Roboto, sans-serif; overflow-wrap: anywhere; }
        .terms > :first-child { margin-top: 0; }
        .terms a { color: ${linkColor}; }
        .terms img, .terms table { max-width: 100%; }
      `}</style>
      <div className="terms" onClick={onClick} dangerouslySetInnerHTML={{ __html: html }} />
    </>
  );
}
