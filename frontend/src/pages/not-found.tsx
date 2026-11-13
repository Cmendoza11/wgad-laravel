import { Head } from '@/components/head';
import { Button } from '@/components/ui/button';
import { Link } from 'react-router';

export default function NotFound() {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center gap-3 p-6 text-center">
            <Head title="Page not found" />
            <p className="text-5xl font-semibold">404</p>
            <p className="text-muted-foreground text-sm">This page does not exist.</p>
            <Button asChild variant="outline">
                <Link to="/">Go to my home page</Link>
            </Button>
        </div>
    );
}
