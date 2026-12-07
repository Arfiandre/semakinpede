import './bootstrap';
import '../css/app.css';

import { createRoot } from 'react-dom/client';
import { createInertiaApp, router, type ResolvedComponent } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { getSiteSettings, syncSiteSettingsFromServer, updateFavicon } from './lib/siteSettingsStorage';

const appName = import.meta.env.VITE_APP_NAME || 'Semakin Pede';

router.on('navigate', (event) => {
    const pageProps = event.detail.page.props as any;
    if (pageProps?.siteSettings) {
        syncSiteSettingsFromServer(pageProps.siteSettings);
    }
});

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) =>
        resolvePageComponent<{ default: ResolvedComponent }>(
            `./Pages/${name}.tsx`,
            import.meta.glob<{ default: ResolvedComponent }>('./Pages/**/*.tsx'),
        ).then((page) => page.default),
    setup({ el, App, props }) {
        const initialSettings = (props.initialPage.props as any)?.siteSettings;
        if (initialSettings) {
            syncSiteSettingsFromServer(initialSettings);
        } else {
            updateFavicon(getSiteSettings().logoUrl);
        }
        const root = createRoot(el);
        root.render(<App {...props} />);
    },
    progress: {
        color: '#D4AF37',
    },
});
