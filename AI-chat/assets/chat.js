(function () {
	var root = document.querySelector("[data-kirjandus-ai]");
	if (!root || !window.kirjandusAiChat) {
		return;
	}

	var log = root.querySelector("[data-log]");
	var form = root.querySelector("[data-form]");
	var input = root.querySelector("[data-input]");
	var clearButton = root.querySelector("[data-clear]");
	var submitButton = form.querySelector('button[type="submit"]');
	var storageKey = "kirjandus-ai-chat";
	var examples = [
		"Mitu kirjet on andmebaasis?",
		"Leia teoseid, mille autor on Anton Hansen Tammsaare.",
		"Milliseid tõlkeid ilmus 2019. aastal?"
	];
	var history = [];
	var busy = false;

	try {
		var stored = JSON.parse(sessionStorage.getItem(storageKey) || "[]");
		if (Array.isArray(stored)) {
			history = stored.filter(function (item) {
				return item && (item.role === "user" || item.role === "assistant") && typeof item.content === "string";
			});
		}
	} catch (error) {
		history = [];
	}

	function addMessage(role, content, pending) {
		var item = document.createElement("div");
		item.className = "kirjandus-ai__msg kirjandus-ai__msg--" + role + (pending ? " kirjandus-ai__msg--pending" : "");
		var paragraph = document.createElement("p");
		paragraph.textContent = content;
		item.appendChild(paragraph);
		log.appendChild(item);
	}

	function render(pending) {
		log.textContent = "";
		if (!history.length && !pending) {
			var list = document.createElement("ul");
			list.className = "kirjandus-ai__examples";
			examples.forEach(function (example) {
				var item = document.createElement("li");
				var button = document.createElement("button");
				button.type = "button";
				button.textContent = example;
				button.addEventListener("click", function () {
					input.value = example;
					input.focus();
				});
				item.appendChild(button);
				list.appendChild(item);
			});
			log.appendChild(list);
		}
		history.forEach(function (item) {
			addMessage(item.role, item.content, false);
		});
		if (pending) {
			addMessage("assistant", "Otsin andmebaasist…", true);
		}
		log.scrollTop = log.scrollHeight;
	}

	function setBusy(next) {
		busy = next;
		input.disabled = next;
		submitButton.disabled = next;
		clearButton.disabled = next;
	}

	function remember() {
		try {
			sessionStorage.setItem(storageKey, JSON.stringify(history.slice(-20)));
		} catch (error) {
			return;
		}
	}

	form.addEventListener("submit", function (event) {
		event.preventDefault();
		if (busy) {
			return;
		}
		var text = input.value.trim();
		if (!text) {
			return;
		}

		var prior = history.slice(-8);
		history.push({ role: "user", content: text });
		input.value = "";
		setBusy(true);
		render(true);

		fetch(window.kirjandusAiChat.restUrl, {
			method: "POST",
			credentials: "same-origin",
			headers: { "Content-Type": "application/json" },
			body: JSON.stringify({ message: text, history: prior })
		})
			.then(function (response) {
				return response.json().then(function (data) {
					return { ok: response.ok, data: data || {} };
				});
			})
			.then(function (result) {
				var reply = "";
				if (result.ok && typeof result.data.reply === "string") {
					reply = result.data.reply;
				} else if (result.data && typeof result.data.message === "string") {
					reply = result.data.message;
				} else if (result.data && typeof result.data.error === "string") {
					reply = result.data.error;
				} else {
					reply = "Vestlus ebaõnnestus.";
				}
				history.push({ role: "assistant", content: reply });
				remember();
			})
			.catch(function () {
				history.push({ role: "assistant", content: "Ühendus ebaõnnestus. Proovi uuesti." });
				remember();
			})
			.then(function () {
				setBusy(false);
				render(false);
				input.focus();
			});
	});

	clearButton.addEventListener("click", function () {
		if (busy) {
			return;
		}
		history = [];
		try {
			sessionStorage.removeItem(storageKey);
		} catch (error) {
			return;
		}
		render(false);
		input.focus();
	});

	input.addEventListener("keydown", function (event) {
		if (event.key === "Enter" && !event.shiftKey) {
			event.preventDefault();
			form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event("submit", { cancelable: true, bubbles: true }));
		}
	});

	render(false);
})();
