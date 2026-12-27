export type MailSecurity = 'starttls' | 'ssl' | 'none';

/** App\Services\Mail\MailServer::describe(). */
export interface MailServer {
    /** saved: chosen on the page; env: MAIL_* of the server; null: none. */
    source: 'saved' | 'env' | null;
    /** Without the saved one Tidebox goes on with MAIL_*. */
    fallback: boolean;
    /** The saved password cannot be read any more (another APP_KEY). */
    unreadable: boolean;
    mailer: string;
    host: string | null;
    port: number | null;
    /** null: not known (MAIL_* uses STARTTLS only if it is offered). */
    security: MailSecurity | null;
    username: string | null;
    has_password: boolean;
    from: string | null;
}

export interface MailError {
    code: string;
    message: string;
}

/** A problem the admin was told about and that lasts. */
export interface OpenAlert {
    key: string;
    title: string;
    page: string;
    sent: boolean;
    /** ISO 8601: when the e-mail went out, or the problem began if none has. */
    at: string;
}
