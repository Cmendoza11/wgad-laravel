import './app.css';

import { AuthProvider } from '@/contexts/auth';
import { ConfirmProvider } from '@/contexts/confirm';
import { FlashProvider } from '@/contexts/flash';
import { initializeTheme } from '@/hooks/use-appearance';
import { AppRoutes } from '@/routes';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router';

// Light / dark mode before the first paint.
initializeTheme();

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <BrowserRouter>
            <AuthProvider>
                <FlashProvider>
                    <ConfirmProvider>
                        <AppRoutes />
                    </ConfirmProvider>
                </FlashProvider>
            </AuthProvider>
        </BrowserRouter>
    </StrictMode>,
);
