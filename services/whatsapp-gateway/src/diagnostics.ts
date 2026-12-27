import { AsyncLocalStorage } from "node:async_hooks";

export const requestContext = new AsyncLocalStorage<{
    request_id: string;
    workspace_id?: string;
    account_id?: string;
    endpoint?: string;
}>();

export function exceptionType(error: unknown) {
    const name =
        error instanceof Error ? error.constructor.name : "UnknownError";
    return /^[A-Za-z]{1,48}$/.test(name) ? name : "Error";
}

export function logFailure(code: string, error: unknown) {
    console.error(
        JSON.stringify({
            ...requestContext.getStore(),
            at: new Date(),
            error_code: code,
            exception: exceptionType(error),
        }),
    );
}
