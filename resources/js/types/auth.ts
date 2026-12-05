export type Role = 'owner' | 'admin' | 'cashier';

export type User = {
    id: number;
    name: string;
    username: string;
    role: Role;
    roleLabel: string;
    twoFactor: boolean;
};

export type Auth = {
    user: User | null;
    permissions: string[];
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};
