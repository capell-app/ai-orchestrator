/*
 * The assistant's own component, for every place it stands in. The conversation is kept in the tab's session storage and
 * nowhere else. `session` is new with each sign-in and for each person, so nobody is shown what somebody else asked.
 */
window.capellAssistantStore = window.capellAssistantStore || {
    key: 'capell-assistant',
    read(session) {
        try {
            const kept = JSON.parse(window.sessionStorage.getItem(this.key))

            if (kept?.session === session && Array.isArray(kept.turns))
                return kept
        } catch (error) {
            // This browser keeps nothing for a tab.
        }

        this.forget()

        return null
    },
    write(kept) {
        try {
            window.sessionStorage.setItem(this.key, JSON.stringify(kept))
        } catch (error) {
            // This browser keeps nothing for a tab.
        }
    },
    forget() {
        try {
            window.sessionStorage.removeItem(this.key)
        } catch (error) {
            // This browser keeps nothing for a tab.
        }
    },
}
window.capellAssistantStates = window.capellAssistantStates || {}
window.capellAssistant = (words = {}) => ({
    words,
    place: words.place,
    open: false,
    unread: false,
    draft: '',
    turns: [],
    // The turn that waits for an answer. Whatever comes back for another one is dropped.
    pending: null,
    // While words go in the draft or come back out of it.
    saving: false,
    nextKey: 1,
    pollAfter: 1500,
    slowAfter: 10000,
    leaving: null,
    going: null,
    init() {
        // The visual editor's page has a panel of its own, and no bar with the button for this one.
        if (
            this.place === 'admin' &&
            !document.querySelector('[data-capell-assistant-button="admin"]')
        )
            return

        this.leaving = (event) => {
            if (
                event.target?.action &&
                event.target.action ===
                    new URL(words.signOutUrl, window.location.href).href
            ) {
                this.pending = null
                this.turns = []
                this.draft = ''
                window.capellAssistantStore.forget()
            }
        }
        document.addEventListener('submit', this.leaving, true)
        // Words that were typed and not sent yet go along to the next screen too.
        this.going = () => this.remember()
        window.addEventListener('pagehide', this.going)

        const kept = this.recall()

        // On a phone the panel covers the screen that was just opened, so there it stays closed.
        if (
            kept?.open &&
            this.place === 'admin' &&
            window.matchMedia('(min-width: 64rem)').matches
        ) {
            this.open = true
            this.scrollToEnd()
        }

        this.tell()
    },
    destroy() {
        if (this.leaving)
            document.removeEventListener('submit', this.leaving, true)
        if (this.going) {
            window.removeEventListener('pagehide', this.going)
            this.remember()
        }

        this.pending = null
    },
    // What was said before in this tab. A change can be kept only where it was offered, so elsewhere it is words to copy.
    recall() {
        if (this.pending) return null

        const kept = window.capellAssistantStore.read(words.session)

        if (!kept) return null

        this.draft = this.draft || (kept.draft ?? '')
        this.turns = kept.turns.map((turn) => ({
            ...this.newTurn(turn.key, turn.question),
            id: turn.id,
            apart: turn.apart ?? '',
            answer: turn.answer,
            problem: turn.problem,
            places: turn.places ?? [],
            nothingFound: turn.nothingFound === true,
            suggestions: [
                ...(turn.suggestions ?? []),
                ...(turn.changes ?? []).map((change) => ({
                    label: change.label,
                    text: change.text,
                    isPlace: true,
                })),
            ],
        }))
        this.nextKey = Math.max(0, ...this.turns.map((turn) => turn.key)) + 1

        const waiting = kept.turns.find((turn) => turn.key === kept.pending)
        const turn = this.turns.find(
            (candidate) => candidate.key === waiting?.key,
        )

        if (turn) this.goOn(turn, waiting.place === this.place)

        return kept
    },
    // Another screen was opened while an answer was on its way.
    async goOn(turn, isHere) {
        if (!isHere || !turn.id) {
            turn.problem = words.noAnswer

            // Left open, it would keep this person from asking anything else for two minutes.
            if (turn.id) this.$wire.$call('stopAssistant', turn.id)

            return
        }

        this.pending = turn.key
        turn.status = words.writing

        try {
            this.finishWhenThere(turn, await this.answerTo(turn))
        } catch (error) {
            this.finishWhenThere(turn, {})
        }
    },
    remember() {
        if (this.turns.length === 0 && this.draft === '') {
            window.capellAssistantStore.forget()

            return
        }

        window.capellAssistantStore.write({
            session: words.session,
            draft: this.draft,
            open: this.open,
            pending: this.pending,
            turns: this.turns.map(
                ({
                    key,
                    id,
                    apart,
                    question,
                    answer,
                    suggestions,
                    changes,
                    places,
                    nothingFound,
                    problem,
                }) => ({
                    key,
                    id,
                    question,
                    answer,
                    suggestions,
                    apart,
                    changes: changes.map(({ label, text }) => ({
                        label,
                        text,
                    })),
                    places,
                    nothingFound,
                    problem,
                    place: this.place,
                }),
            ),
        })
    },
    newTurn(key, question) {
        return {
            key,
            id: null,
            apart: words.apart ?? '',
            question,
            status: '',
            answer: '',
            suggestions: [],
            places: [],
            nothingFound: false,
            changes: [],
            changeProblem: '',
            problem: '',
            copied: null,
        }
    },
    show() {
        // What was said in the other place meanwhile, unless something here can still be kept or undone.
        if (!this.turns.some((turn) => turn.changes.length > 0)) this.recall()

        this.open = true
        this.unread = false
        this.tell()
        this.$nextTick(() => {
            this.$refs.question.focus({ preventScroll: true })
            this.scrollToEnd()
        })
    },
    // Makes room for the panel of a widget. A question goes on, and the button shows a dot when the answer is there.
    hide() {
        this.open = false
        this.tell()
    },
    close() {
        this.hide()
        document
            .querySelector(`[data-capell-assistant-button="${this.place}"]`)
            ?.focus()
    },
    tell() {
        window.capellAssistantStates[this.place] = {
            open: this.open,
            unread: this.unread,
        }
        window.dispatchEvent(
            new CustomEvent('capell-ai-assistant-state', {
                detail: {
                    place: this.place,
                    open: this.open,
                    unread: this.unread,
                },
            }),
        )
        if (this.place === 'admin')
            document.documentElement.toggleAttribute(
                'data-capell-assistant-open',
                this.open,
            )
        if (this.turns.length > 0 || this.draft !== '') this.remember()
    },
    sendOnEnter(event) {
        // Shift makes a new line, and Enter also ends a word typed with an input method.
        if (event.shiftKey || event.isComposing) return

        event.preventDefault()
        this.ask(this.draft)
    },
    async ask(question) {
        question = question.trim()

        if (question === '' || this.pending) return

        // Where contact details go out unhidden, only what was said about that same site goes along.
        const earlier = this.turns
            .filter(
                (turn) =>
                    turn.answer && (!words.apart || turn.apart === words.apart),
            )
            .map((turn) => ({
                question: turn.question,
                answer: this.said(turn),
            }))

        this.turns.push({
            ...this.newTurn(this.nextKey++, question),
            status: words.reading,
        })
        // Read back, so that a change to it is seen on the screen.
        const turn = this.turns[this.turns.length - 1]

        this.pending = turn.key
        this.draft = ''
        this.remember()
        this.scrollToEnd()

        const slow = window.setTimeout(() => {
            if (this.pending === turn.key) turn.status = words.slow
        }, this.slowAfter)

        try {
            const reply = await this.$wire.$call(
                'askAssistant',
                question,
                earlier,
            )

            turn.id = reply?.id ?? null

            // Stopped before the question had a number: now it can be taken back.
            if (this.pending !== turn.key) {
                if (turn.id) this.$wire.$call('stopAssistant', turn.id)

                return
            }

            if (turn.id && turn.status === words.reading)
                turn.status = words.writing

            this.remember()
            this.finishWhenThere(
                turn,
                turn.id ? await this.answerTo(turn) : reply,
            )
        } catch (error) {
            // The page itself says what is wrong with the connection.
            this.finishWhenThere(turn, {})
        } finally {
            window.clearTimeout(slow)
        }
    },
    // Asks until the answer is there, or nobody waits for it any more.
    async answerTo(turn) {
        for (;;) {
            await new Promise((resolve) =>
                window.setTimeout(resolve, this.pollAfter),
            )

            if (this.pending !== turn.key) return null

            const reply = await this.$wire.$call('readAssistantAnswer', turn.id)

            if (!reply?.waiting) return reply
        }
    },
    finishWhenThere(turn, reply) {
        if (this.pending === turn.key) this.finish(turn, reply ?? {})
    },
    finish(turn, reply) {
        this.pending = null
        turn.status = ''
        turn.answer = reply.answer ?? ''
        turn.suggestions = reply.suggestions ?? []
        turn.places = reply.places ?? []
        turn.nothingFound = reply.nothingFound === true
        turn.changes = (reply.changes ?? []).map((change) => ({
            ...change,
            state: 'open',
            now: change.old,
        }))
        turn.changeProblem = reply.leftOut ? words.leftOut : ''
        turn.problem = reply.answer ? '' : (reply.problem ?? words.noAnswer)
        this.unread = !this.open
        this.tell()
        this.scrollToEnd()
    },
    // What the assistant said, with its suggestions, so that "make the second one shorter" can be answered. Of what
    // was found only screens and public pages are named: the rest can be customers. Where a change goes is not said either,
    // because that is a name from the admin.
    said(turn) {
        return [
            turn.answer,
            ...turn.suggestions.map((suggestion) =>
                suggestion.isPlace
                    ? suggestion.text
                    : `${suggestion.label}: ${suggestion.text}`,
            ),
            ...turn.changes.map((change) => change.text),
            ...turn.places
                .filter((found) => found.isNamed === true)
                .map((found) => found.title),
        ].join('\n')
    },
    changesOf(turn, state) {
        return turn.changes.filter((change) => change.state === state)
    },
    keep(turn, changes) {
        return this.putInDraft(turn, changes, 'kept')
    },
    undo(turn, changes) {
        return this.putInDraft(turn, changes, 'open')
    },
    // The server answers with the words as they are now, for each one it changed.
    async putInDraft(turn, changes, state) {
        if (this.saving) return

        const isKept = state === 'kept'
        const buttons = this.buttonsInFocus()

        this.saving = true
        turn.changeProblem = ''

        try {
            const reply = await this.$wire.$call(
                'changeWordsInDraft',
                changes.map((change) => ({
                    mark: change.mark,
                    old: change.now,
                    text: isKept ? change.text : change.old,
                })),
            )

            changes.forEach((change) => {
                if (reply?.done?.[change.mark] === undefined) return

                change.now = reply.done[change.mark]
                change.state = state
            })
            turn.changeProblem = reply
                ? (reply.problem ?? '')
                : words.notChanged
        } catch (error) {
            turn.changeProblem = words.notChanged
        } finally {
            this.saving = false
            this.returnFocusTo(buttons)
        }
    },
    discard(change) {
        const buttons = this.buttonsInFocus()

        change.state = 'discarded'
        this.returnFocusTo(buttons)
    },
    buttonsInFocus() {
        return (
            document.activeElement?.closest('.capell-assistant-decide') ?? null
        )
    },
    // The button that was pressed goes, and the keyboard would start again at the top of the page.
    returnFocusTo(buttons) {
        if (!buttons) return

        // What takes its place is shown a moment later.
        this.$nextTick(() =>
            window.setTimeout(() => {
                const focused = document.activeElement

                if (
                    focused &&
                    focused !== document.body &&
                    !buttons.contains(focused)
                )
                    return

                const next = [...buttons.querySelectorAll('button')].find(
                    (button) => button.offsetParent,
                )

                ;(next ?? this.$refs.talk).focus({ preventScroll: true })
            }),
        )
    },
    stop() {
        const turn = this.turns.find(
            (candidate) => candidate.key === this.pending,
        )

        this.pending = null

        if (!turn) return

        turn.status = ''
        turn.problem = words.stopped

        if (turn.id) this.$wire.$call('stopAssistant', turn.id)

        this.remember()
        this.$refs.question.focus({ preventScroll: true })
    },
    tryAgain(turn) {
        if (this.pending) return

        // When the connection broke, the server still has the question open and would refuse a second one.
        if (turn.id) this.$wire.$call('stopAssistant', turn.id)

        this.turns = this.turns.filter(
            (candidate) => candidate.key !== turn.key,
        )
        this.ask(turn.question)
    },
    startAgain() {
        this.turns = []
        window.capellAssistantStore.forget()
        this.$refs.question.focus({ preventScroll: true })
    },
    async copy(turn, index) {
        try {
            await navigator.clipboard.writeText(turn.suggestions[index].text)
        } catch (error) {
            return
        }

        turn.copied = index
        window.setTimeout(() => {
            if (turn.copied === index) turn.copied = null
        }, 2000)
    },
    scrollToEnd() {
        this.$nextTick(() => {
            this.$refs.talk.scrollTop = this.$refs.talk.scrollHeight
        })
    },
})
