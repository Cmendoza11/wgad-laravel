import { useEffect } from 'react';

const appName = import.meta.env.VITE_APP_NAME || 'WGAD Scoring System';

/** Sets the browser tab title: "<title> - <app name>". */
export function Head({ title }: { title: string }) {
    useEffect(() => {
        document.title = `${title} - ${appName}`;
    }, [title]);

    return null;
}
