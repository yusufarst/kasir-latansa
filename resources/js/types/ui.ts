export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
    /** Server-built undo (docs/04 §9.3): posting the URL reverses the action. */
    undo?: { url: string; action: string };
};
