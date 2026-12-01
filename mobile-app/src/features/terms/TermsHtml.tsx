'use dom';

import DOMPurify from 'dompurify';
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
    // In-page anchors (#section) scroll inside the WebView; only other links leave the app.
    if (!link || link.getAttribute('href')?.startsWith('#')) return;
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
      {/* The API returns the stored HTML as is, so remove scripts and event handlers before the WebView runs them. */}
      <div
        className="terms"
        onClick={onClick}
        dangerouslySetInnerHTML={{ __html: DOMPurify.sanitize(html) }}
      />
    </>
  );
}
