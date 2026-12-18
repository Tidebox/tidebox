/**
 * The commands that set up the optional ML service (docs/ml.md), written
 * for one shell with the real paths of this server: the user copies them
 * as they are.
 */
export type SetupShell = 'sh' | 'fish' | 'powershell';

export const SETUP_SHELLS: { key: SetupShell; label: string }[] = [
    { key: 'sh', label: 'bash / zsh' },
    { key: 'fish', label: 'fish' },
    { key: 'powershell', label: 'PowerShell' },
];

export interface SetupPaths {
    /** The Docker image: the steps are ./tidebox ml on. */
    docker: boolean;
    /** Absolute path of the ml/ folder of this Tidebox. */
    ml_path: string;
    /** Absolute path of its .env file. */
    env_path: string;
}

const URL = 'http://127.0.0.1:8091';

const EXPORT_DEPS =
    'open_clip_torch==2.29.0 transformers==4.46.3 onnx==1.17.0 onnxruntime==1.20.1 tokenizers';

/** A path as a single-quoted word of the shell. */
function quote(shell: SetupShell, path: string): string {
    switch (shell) {
        case 'powershell':
            return `'${path.replaceAll("'", "''")}'`;
        case 'fish':
            return `'${path.replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'`;
        default:
            return `'${path.replaceAll("'", "'\\''")}'`;
    }
}

/** The commands of steps 1 to 4, one block each. */
export function setupCommands(shell: SetupShell, paths: SetupPaths): string[] {
    const ml = quote(shell, paths.ml_path);
    const env = quote(shell, paths.env_path);

    if (shell === 'powershell') {
        return [
            [
                `Set-Location ${ml}`,
                'python -m venv .venv',
                '.venv\\Scripts\\pip install .',
            ].join('\n'),
            [
                'python -m venv .venv-export',
                '.venv-export\\Scripts\\pip install torch --index-url https://download.pytorch.org/whl/cpu',
                `.venv-export\\Scripts\\pip install ${EXPORT_DEPS}`,
                '.venv-export\\Scripts\\python tools\\export_clip.py models\\clip-xlmr-b32',
            ].join('\n'),
            [
                '$bytes = New-Object byte[] 32',
                '[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)',
                "$env:TIDEBOX_ML_TOKEN = -join ($bytes | ForEach-Object { $_.ToString('x2') })",
                `Add-Content -Path ${env} -Value "\`nTIDEBOX_ML_URL=${URL}\`nTIDEBOX_ML_TOKEN=$env:TIDEBOX_ML_TOKEN"`,
            ].join('\n'),
            '.venv\\Scripts\\tidebox-ml.exe',
        ];
    }

    const token =
        shell === 'fish'
            ? [
                  'set -gx TIDEBOX_ML_TOKEN (openssl rand -hex 32)',
                  `printf '\\nTIDEBOX_ML_URL=${URL}\\nTIDEBOX_ML_TOKEN=%s\\n' $TIDEBOX_ML_TOKEN >> ${env}`,
              ]
            : [
                  'export TIDEBOX_ML_TOKEN=$(openssl rand -hex 32)',
                  `printf '\\nTIDEBOX_ML_URL=${URL}\\nTIDEBOX_ML_TOKEN=%s\\n' "$TIDEBOX_ML_TOKEN" >> ${env}`,
              ];

    return [
        [`cd ${ml}`, 'python3 -m venv .venv', '.venv/bin/pip install .'].join(
            '\n',
        ),
        [
            'python3 -m venv .venv-export',
            '.venv-export/bin/pip install torch --index-url https://download.pytorch.org/whl/cpu',
            `.venv-export/bin/pip install ${EXPORT_DEPS}`,
            '.venv-export/bin/python tools/export_clip.py models/clip-xlmr-b32',
        ].join('\n'),
        token.join('\n'),
        '.venv/bin/tidebox-ml',
    ];
}

/**
 * The commands of the Docker steps (an install made by install.sh): turn
 * the service on with the helper; refresh a helper too old to know "ml";
 * nothing to type for the last step.
 */
export function dockerCommands(): string[] {
    return [
        './tidebox ml on',
        'curl -fsSL https://tidebox.dev/install.sh | sh',
        '',
    ];
}
