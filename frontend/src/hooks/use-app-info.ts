import { api } from '@/lib/api';
import { type AppInfo } from '@/types';
import { useEffect, useState } from 'react';

// aiLocal: false until the server says otherwise, so the privacy notice never understates where proposals go.
const fallback: AppInfo = {
    institution: 'Mindoro State University',
    campus: 'Bongabong Campus',
    office: 'Gender and Development (GAD) Office',
    aiLocal: false,
    aiProvider: 'an outside AI service',
    googleLogin: false,
};

let cached: AppInfo | null = null;
let request: Promise<AppInfo> | null = null;

function load(): Promise<AppInfo> {
    request ??= api
        .get<AppInfo>('/app-info')
        .then((res) => (cached = res.data))
        .catch(() => {
            request = null; // try again next time
            return fallback;
        });
    return request;
}

/** Call after the administrator changes the names under Settings. */
export function setAppInfo(names: Pick<AppInfo, 'institution' | 'campus' | 'office'>) {
    const info = { ...(cached ?? fallback), ...names };
    cached = info;
    request = Promise.resolve(info);
}

/**
 * Institution, campus and GAD office names (Admin → Settings), fetched once per page load.
 */
export function useAppInfo(): AppInfo {
    const [info, setInfo] = useState<AppInfo>(cached ?? fallback);

    useEffect(() => {
        let active = true;
        load().then((value) => active && setInfo(value));
        return () => {
            active = false;
        };
    }, []);

    return info;
}
