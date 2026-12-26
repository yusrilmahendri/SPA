export interface User {
    id: number;
    name: string;
    email: string;
    email_verified_at?: string; super_admin:boolean;
}

export type PageProps<
    T extends Record<string, unknown> = Record<string, unknown>,
> = T & {
    internalGateway:boolean; membership:string|null; spaces:{id:number;name:string}[];
    auth: {
        user: User;
    };
};
