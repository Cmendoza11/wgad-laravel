import AppLogoIcon from '@/components/app-logo-icon';
import { useAppInfo } from '@/hooks/use-app-info';

export default function AppLogo() {
    const { institution, campus } = useAppInfo();

    return (
        <>
            <AppLogoIcon className="size-8" />
            <div className="ml-1 grid flex-1 text-left text-sm">
                <span className="mb-0.5 truncate leading-none font-semibold tracking-tight text-white">WGAD Scoring</span>
                <span className="text-sidebar-foreground/80 truncate text-xs" title={`${institution} – ${campus}`}>
                    {campus}
                </span>
            </div>
        </>
    );
}
