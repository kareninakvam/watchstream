const $ = (id) => document.getElementById(id);
if ($("guide")) $("guide").onclick = () => $("helpbox").showModal();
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

    let purchase;
    const icons = {
        "demo-moon":
            '<path fill="currentColor" d="M16 2a10 10 0 1 0 7 17A12 12 0 0 1 16 2m4 4 1 3 3 1-3 1-1 3-1-3-3-1 3-1Z"/>',
        "demo-track":
            '<path fill="currentColor" d="M9 6 24 3v18a5 4 0 1 1-3-4V10l-9 2v12a5 4 0 1 1-3-4Z"/>',
        "demo-cat": '<use href="#cat"/>',
    };
    function showShop(data) {
        $("rewards").replaceChildren(
            ...data.rewards.map((reward) => {
                const card = document.createElement("article");
                card.innerHTML =
                    '<span class="art"><svg viewBox="0 0 32 32" aria-hidden="true">' +
                    icons[reward.sku] +
                    '</svg></span><div class="detail"><h3></h3><small></small></div><p></p><div class="price"><b></b><button>Redeem</button></div>';
                const sold = !reward.is_active || reward.stock === 0;
                card.querySelector("h3").textContent = reward.title;
                card.querySelector("small").textContent = sold
                    ? "Sold out"
                    : reward.stock + " left";
                card.querySelector("p").textContent = reward.description;
                card.querySelector("b").textContent = reward.price + " pts";
                const button = card.querySelector("button");
                button.disabled = sold || data.balance < reward.price;
                if (button.disabled)
                    button.textContent = sold
                        ? "Sold out"
                        : "Need " + (reward.price - data.balance) + " more";
                button.onclick = () => {
                    purchase = {
                        sku: reward.sku,
                        price: reward.price,
                        key: crypto.randomUUID(),
                    };
                    $("summary").textContent =
                        "Spend " +
                        reward.price +
                        " points on " +
                        reward.title +
                        "? Your balance will be " +
                        (data.balance - reward.price) +
                        " points.";
                    $("confirm").textContent = "Redeem";
                    $("purchase").showModal();
                };
                return card;
            }),
        );
    }
    $("cancel").onclick = () => $("purchase").close();
    $("confirm").onclick = () => request("redeem");
    $("refresh").onclick = () => request("state");

    function draw(data) {
        showShop(data);
        origin = Date.now() - data.elapsed * 1000;
        tick();
        $("balance").textContent = data.balance;
        $("ledger").textContent = data.history.length
            ? ""
            : "Send a message to earn your first points.";
        for (const credit of data.history) {
            const item = document.createElement("p");
            item.textContent = credit.reward
                ? credit.reward +
                  " · " +
                  (credit.type === "refund" ? "points refunded" : credit.status)
                : "Window " +
                  (credit.window_index + 1) +
                  " · Chat participation";
            const amount = document.createElement("b");
            if (credit.amount < 0) amount.className = "debit";
            amount.textContent =
                (credit.amount > 0 ? "+" : "") + credit.amount + " pts";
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
        $("confirm").disabled = true;
        $("cancel").disabled = true;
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
                    action === "send"
                        ? { action, message }
                        : action === "redeem"
                          ? { action, ...purchase }
                          : { action },
                ),
            });
            const data = await response.json();
            if (!response.ok && !(response.status === 409 && data.rewards))
                throw new Error();
            if (action === "redeem") {
                $("purchase").close();
                $("result").classList.toggle("error", !!data.error);
                $("result").textContent =
                    data.error ||
                    "Request #" +
                        data.receipt.id +
                        " · " +
                        data.receipt.reward_title +
                        " · " +
                        data.receipt.price +
                        " points · " +
                        data.receipt.status;
            }
            if (action === "reset") $("result").textContent = "";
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
            if (action === "redeem") {
                $("summary").textContent =
                    "Could not confirm the result. Retry this request safely with the same ID.";
                $("confirm").textContent = "Retry";
            }
            notice("Could not sync. Check the server and reload the page.");
        } finally {
            $("confirm").disabled = false;
            $("cancel").disabled = false;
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
    window.addEventListener("pageshow", (event) => {
        if (event.persisted) {
            $("result").textContent = "";
            request("state");
        }
    });
    request("state");
}

document.querySelectorAll("[data-open]").forEach((button) => {
    button.onclick = () => $(button.dataset.open).showModal();
});
document.querySelectorAll("[data-close]").forEach((button) => {
    button.onclick = () => button.closest("dialog").close();
});
