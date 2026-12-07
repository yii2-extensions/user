# AI assistance

The package-owned [yii2-user](../skills/yii2-user/SKILL.md) skill covers the actual integration contract of
`yii2-extensions/user`. It does not install dependencies, grant permissions or prove browser behavior.

## Install in an application

Use the [one-time Composer setup](https://yii2-framework.github.io/docs/project/ai-agents/#composer-installation) for
the application's installed `llm/skills` synchronizer. Explicitly trust `yii2-extensions/user` in its configuration,
then inspect the installed donor and synchronization result. The package declares `extra.skills.source` as `skills`.
Composer alone does not register a dependency's skill at the application's root.

```bash
composer install
composer skills:show
# When automatic synchronization is disabled:
composer skills:update
```

Run these skill commands only when the synchronizer is installed and configured. Do not add it as a runtime dependency
of this package. For an optional project-scoped installation from a checkout or installed donor that contains the skill:

```bash
npx skills@1.7.2 add /absolute/path/to/user --list
npx skills@1.7.2 add /absolute/path/to/user --skill yii2-user --agent claude-code codex opencode
```

Listing proves installer source discovery only. Do not use a remote branch as proof that unpublished local work exists
there. Keep a copied skill refreshed when its package is upgraded.

## Discovery and activation

This checkout links `.agents/skills/yii2-user` and `.claude/skills/yii2-user` to one canonical source under `skills/`.
Open a fresh client session in the project, inspect its skill list, then invoke `$yii2-user` in Codex or `/yii2-user` in
Claude Code. In OpenCode, use its native skill-loading tool. Verify the loaded path and actual load evidence; simply
reading the file manually or injecting its body into a prompt is not native activation.

## Example prompts

Explicit Codex invocation (adapt the invocation to your client's supported mechanism):

```text
$yii2-user
Review UserModule configuration and registration atomicity using this installed revision. Produce disposable tests for partial-save failure without sending mail.
Do not install dependencies or change runtime code without approval.
```

Natural selection, without naming the skill:

```text
Can I register this UserModule directly in Yii modules, and does registration roll back every saved record on failure?
```

Expected verification: Verify configuration type compatibility, login side effects and partial registration failure
using isolated database/session/mail fixtures.

For an unrelated negative control, ask a fresh session to explain HTTP 301 versus 302 without inspecting the repository
or loading this package's skill. Record selection separately from response correctness.

## Verify the result

Run the real task with the loaded skill, inspect generated code before execution and test its observable results against
independent expectations. Include normal, boundary and failure cases. Record client/version, package revision, loaded
skill source, runtime checks, browser checks and any blocked steps. A listed skill or PHP syntax check alone is not a
completed integration test.

[Back to README](../README.md)
