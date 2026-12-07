# Install third-party design skills

- P1 Identify the official skill directories and pin their upstream revisions.
- P2 Install those directories in `.agents/skills` in `battlefront-capstone` and `battlefront-mobile` for Codex discovery. Preserve upstream supporting files and license notices.
- P3 Verify that all six skill directories contain a `SKILL.md` and that the two installations have identical files.
- P4 Install the global Astryx CLI and verify a read-only documentation command from both project directories.
- P5 Register the 21st MCP endpoint in the shared local Codex configuration using an environment-variable reference and verify authenticated tool discovery when credentials are available.

| Upstream | Revision | Installed skills |
| --- | --- | --- |
| nutlope/hallmark | `04977e15f3dfd6ee4b74c887dac3eb52665d6c92` | `hallmark` |
| meta/astryx | `7d6a745af49b99b05607bcbafbc33114a2b5451a` | `astryx` |
| lucasmarkes/hairline | `034f4bf9902c6adcf3cf39d82f85e6010cb4e094` | `hairline-adopt`, `hairline-create` |
| 21st-dev/magic-mcp | `6b5299e8a83ceffa73d4fc4e148905bb3eeeeb55` | `21st-ui` |
| heydamir/unslop | `8091f22aaf303843caf45528541f746b4767e3de` | `unslop` |
