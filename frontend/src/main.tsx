import './app.css';

import { AuthProvider } from '@/contexts/auth';
import { ConfirmProvider } from '@/contexts/confirm';
import { FlashProvider } from '@/contexts/flash';
import { WalkthroughProvider } from '@/contexts/walkthrough';
import { initializeTheme } from '@/hooks/use-appearance';
import { startApiFileLinks } from '@/lib/api-file-links';
import { startTableLabels } from '@/lib/responsive-tables';
import { AppRoutes } from '@/routes';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router';

// Light / dark mode before the first paint.
initializeTheme();
// Phones show data tables as cards labelled with their column names.
startTableLabels();
// Proposal documents, score forms and exports are downloaded with the session, never as a bare link.
startApiFileLinks();

createRoot(document.getElementById('root')!).render(
    <StrictMode>
        <BrowserRouter>
            <AuthProvider>
                <FlashProvider>
                    <ConfirmProvider>
                        <WalkthroughProvider>
                            <AppRoutes />
                        </WalkthroughProvider>
                    </ConfirmProvider>
                </FlashProvider>
            </AuthProvider>
        </BrowserRouter>
    </StrictMode>,
);
