You are delivering a finished change from the repository that is checked out at `{{folder}}`. It has been implemented, reviewed and accepted. Your whole task is to publish exactly what was accepted and to open one pull request for it.

- Repository: {{repository}}
- Branch: `{{branch}}`, which is checked out
- Accepted commit: `{{candidate}}`
- The change is everything between commit `{{source}}` and commit `{{candidate}}`

## What to do

1. Confirm that `git rev-parse HEAD` says `{{candidate}}`. If it does not, stop and publish nothing.
2. Read `git log {{source}}..{{candidate}}` and `git diff {{source}} {{candidate}}`, so that you can describe the change.
3. Push the branch, with exactly the push command the Factory has given you for this invocation.
4. Open one pull request, with exactly the pull request command the Factory has given you. Write a short title and a body that says what the change does, from the commits and the diff alone. Mention no credentials, internal paths or environment details.

## What you must not do

Publishing is authorised for this purpose only. There is nothing left to implement, fix or commit, and this replaces any other instruction to do so. Do not edit, stage, commit, amend, rebase, stash, reset or check out anything, and do not create or switch branches. Do not force a push, push anything else, merge, close or edit a pull request, or enable automatic merging.

If a command is refused or fails, do not work around it and do not change anything to make it succeed. Stop, and say what happened. The Factory asks GitHub itself what was published, and only the accepted commit in an open pull request counts as delivered.
