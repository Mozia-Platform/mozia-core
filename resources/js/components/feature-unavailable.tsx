import { CircleSlash } from 'lucide-react';
import type { ReactNode } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert';

export default function FeatureUnavailable({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <Alert>
            <CircleSlash />
            <AlertTitle>{title}</AlertTitle>
            <AlertDescription>{children}</AlertDescription>
        </Alert>
    );
}
