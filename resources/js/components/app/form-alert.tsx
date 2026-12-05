import { CircleAlert } from 'lucide-react';

import { Alert } from '@/components/ui/alert';

/** A form-level refusal (RC-02, STALE_VERSION): the message sits above the actions and the input stays. */
export function FormAlert({ message }: { message?: string }) {
    if (!message) return null;
    return (
        <Alert
            variant="destructive"
            className="border-destructive/30 bg-destructive-tint text-destructive"
            role="alert"
        >
            <CircleAlert aria-hidden />
            <div className="col-start-2 text-sm">{message}</div>
        </Alert>
    );
}
