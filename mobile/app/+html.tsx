import { ScrollViewStyleReset } from 'expo-router/html';
import type { PropsWithChildren } from 'react';

/**
 * Static document for the public site. The App Store link has to be in this
 * HTML: Google reads the file before the app renders.
 */
export default function Root({ children }: PropsWithChildren) {
  return (
    <html lang="en">
      <head>
        <meta charSet="utf-8" />
        <meta httpEquiv="X-UA-Compatible" content="IE=edge" />
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no" />
        <title>WAYOA — Know where to go</title>
        <meta
          name="description"
          content="WAYOA helps travellers discover, plan and book experiences that fit their journey."
        />
        <meta name="theme-color" content="#0D1B2A" />
        <link rel="icon" href="/favicon.ico" />
        <ScrollViewStyleReset />
      </head>
      <body>
        <p style={{ margin: 0, padding: '12px 16px 0', textAlign: 'center', color: '#C5D4F5', font: '13px/1.4 -apple-system, BlinkMacSystemFont, sans-serif' }}>
          <a href="https://apps.apple.com/app/id6822037408" style={{ color: '#C5D4F5' }}>WAYOA on the App Store</a>.
        </p>
        {children}
      </body>
    </html>
  );
}
