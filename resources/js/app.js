const $ = (id) => document.getElementById(id);
$("guide").onclick = () => $("helpbox").showModal();
if ($("send")) start();

function start() {
    const input = document.querySelector("#send input");
    const clock = (n) =>
        [Math.floor(n / 3600), Math.floor(n / 60) % 60, n % 60]
            .map((i) => String(i).padStart(2, "0"))
            .join(":");
    let origin = Date.now(),
        busy = false,
        timer,
        pendingSince,
        previous;
    const tick = () => {
        const seconds = Math.floor((Date.now() - origin) / 1000);
        $("time").textContent = clock(seconds);
        $("remaining").textContent = clock(300 - (seconds % 300)).slice(3);
    };
    setInterval(tick, 1000);
    new ResizeObserver(() => {
        if ($("messages").childElementCount)
            $("feed").scrollTop = $("feed").scrollHeight;
    }).observe($("feed"));

    function line(name, text, color, status = "") {
        const row = document.createElement("div");
        row.className = "line";
        row.innerHTML =
            '<span class="avatar"><svg><use href="#cat"/></svg></span><div><b></b><span></span><i></i></div>';
        row.firstChild.style.background = color + "28";
        row.firstChild.style.color = row.querySelector("b").style.color = color;
        row.querySelector("b").textContent = name;
        row.querySelector(":scope > div > span").textContent = text;
        row.querySelector("i").textContent = status;
        return row;
    }

    const samples = [
        ["mika", "this view is everything 🌙", "#d4a3ff"],
        ["bytefox", "who else is coding tonight?", "#75e1cf"],
        ["peachie", "me! working on my portfolio", "#ffa6bb"],
        ["kaito", "that little cat with the headphones 😭", "#8cbcff"],
        ["nova", "just finished my last test ✨", "#ffc779"],
        ["mika", "gg nova!!", "#d4a3ff"],
        ["bytefox", "one more commit and then sleep", "#75e1cf"],
    ];
    $("samples").replaceChildren(...samples.map((args) => line(...args)));

    function draw(data) {
        origin = Date.now() - data.elapsed * 1000;
        tick();
        $("balance").textContent = data.balance;
        $("ledger").textContent = data.credits.length
            ? ""
            : "Send a message to earn your first points.";
        for (const credit of data.credits) {
            const item = document.createElement("p");
            item.textContent =
                "Window " + (credit.window_index + 1) + " · Chat participation";
            const amount = document.createElement("b");
            amount.textContent = "+" + credit.amount + " pts";
            item.append(amount);
            $("ledger").append(item);
        }
        const current = JSON.stringify(data.messages);
        if (previous !== current) {
            $("messages").replaceChildren(
                ...data.messages.map((m) =>
                    line("You", m.text, "#c4a5ff", m.status),
                ),
            );
            if (data.messages.length)
                $("feed").scrollTop = $("feed").scrollHeight;
            previous = current;
        }
        $("replay").disabled = data.messages.at(-1)?.status !== "processed";
    }

    async function request(action) {
        if (busy) {
            if (action !== "state")
                $("notice").textContent =
                    "Syncing, please try again in a moment.";
            return;
        }
        clearTimeout(timer);
        busy = true;
        const message = input.value.trim();
        const notice = (text) => ($("notice").textContent = text);
        try {
            const response = await fetch("/simulator", {
                method: "POST",
                headers: {
                    Accept: "application/json",
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": document.querySelector(
                        "meta[name=csrf-token]",
                    ).content,
                },
                body: JSON.stringify(
                    action === "send" ? { action, message } : { action },
                ),
            });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (action === "send" && input.value.trim() === message)
                input.value = "";
            draw(data);
            if (data.messages.some((m) => m.status === "pending")) {
                pendingSince ??= Date.now();
                const slow = Date.now() - pendingSince > 12000;
                notice(
                    slow
                        ? "Still queued. Check that Horizon is running."
                        : "Waiting for the chat worker…",
                );
                timer = setTimeout(() => request("state"), slow ? 4000 : 1200);
            } else {
                pendingSince = null;
                const last = data.messages.at(-1);
                if (last && last.status !== "processed")
                    notice(
                        "Message " +
                            last.status +
                            ". Check the event in Horizon.",
                    );
                else if (action === "replay")
                    notice(
                        "Replay queued. Processed events cannot earn twice.",
                    );
                else if (
                    data.credits.some(
                        (c) =>
                            c.window_index === Math.floor(data.elapsed / 300),
                    )
                )
                    notice("10 points earned this window. Try the next one!");
                else notice("Chat to earn 10 points every 5 minutes.");
            }
        } catch {
            notice("Could not sync. Check the server and reload the page.");
        } finally {
            busy = false;
        }
    }
    $("send").onsubmit = (e) => {
        e.preventDefault();
        if (input.value.trim()) request("send");
    };
    for (const action of ["next", "replay", "reset"]) {
        $(action).onclick = () => {
            if (
                action !== "reset" ||
                confirm("Start a new demo with zero points?")
            )
                request(action);
        };
    }
    request("state");
}
