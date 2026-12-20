class Pronunciation {
    constructor(notify) {
        this.notify = notify;
        this.select = document.getElementById('speech-accent');
        this.status = document.getElementById('speech-status');
        this.progress = document.getElementById('speech-progress');
        this.downloadButton = document.getElementById('speech-download');
        this.removeButton = document.getElementById('speech-remove');
        this.speech = window.speechSynthesis;
        this.models = new Set(['en_GB-northern_english_male-medium', 'en_US-lessac-medium']);
        this.downloaded = new Set();
        this.busy = false;
        this.worker = null;
        this.workerVoice = null;
        this.audio = null;

        const savedVoice = localStorage.getItem('english_vocab_speech_accent');
        if (Array.from(this.select.options).some(option => option.value === savedVoice)) {
            this.select.value = savedVoice;
        }
        this.select.addEventListener('change', () => {
            localStorage.setItem('english_vocab_speech_accent', this.select.value);
        });
        this.speech?.addEventListener('voiceschanged', () => {
            if (!this.models.has(this.select.value)) this.render();
        });
        this.changeVoice();
    }

    async changeVoice() {
        const voice = this.select.value;
        localStorage.setItem('english_vocab_speech_accent', voice);
        if (this.worker && this.workerVoice !== voice) this.stopWorker();
        this.stopAudio();
        this.render();
        if (this.models.has(voice) && this.canDownload()) {
            await this.runModel('list', voice, undefined, 'Checking saved voices…');
        }
    }

    canDownload() {
        return window.isSecureContext && typeof Worker === 'function' && Boolean(navigator.storage?.getDirectory);
    }

    deviceVoice() {
        const voices = (this.speech?.getVoices() ?? []).filter(voice => /^en(?:[-_]|$)/i.test(voice.lang));
        const accent = this.select.value === 'auto' ? 'en-gb' : this.select.value.toLowerCase();
        const matches = voices.filter(voice => voice.lang.toLowerCase().replaceAll('_', '-').split('-').slice(0, 2).join('-') === accent);
        return matches.find(voice => voice.default) || matches[0] ||
            (this.select.value === 'auto' ? voices.find(voice => voice.default) || voices[0] : undefined);
    }

    render(message) {
        const voice = this.select.value;
        const model = this.models.has(voice);
        const ready = this.downloaded.has(voice);
        this.downloadButton.hidden = !model || ready || !this.canDownload();
        this.removeButton.hidden = !model || !ready;
        this.downloadButton.disabled = this.busy;
        this.removeButton.disabled = this.busy;
        this.select.disabled = this.busy;

        if (message) {
            this.status.textContent = message;
        } else if (model) {
            this.status.textContent = !this.canDownload()
                ? 'In-browser downloads require HTTPS or localhost and browser storage.'
                : ready ? 'Voice downloaded. Ready to play.'
                    : '63.2 MB voice model. Play sample or tap a word to download it automatically.';
        } else {
            const available = this.deviceVoice();
            this.status.textContent = available
                ? `Detected voice: ${available.name} (${available.lang}).`
                : 'No matching English voice detected. Choose another accent, download a voice, or follow the installation guide for your system.';
        }
    }

    async play(text) {
        if (this.busy || !text.trim()) return;
        const voice = this.select.value;
        this.stopAudio();
        if (this.models.has(voice)) {
            await this.runModel('play', voice, text, this.downloaded.has(voice) ? 'Preparing pronunciation…' : 'Downloading voice…');
            return;
        }

        const available = this.deviceVoice();
        if (!available || !window.SpeechSynthesisUtterance) {
            this.notify('No matching English voice. Open Pronunciation and voice downloads in Word Bank.', 'error');
            return;
        }
        const utterance = new window.SpeechSynthesisUtterance(text);
        utterance.lang = available.lang;
        utterance.voice = available;
        utterance.rate = 0.9;
        utterance.onerror = ({ error }) => {
            if (error !== 'canceled' && error !== 'interrupted') {
                this.notify('Could not play this device voice. Try another voice in Word Bank.', 'error');
            }
        };
        this.speech.speak(utterance);
    }

    download() {
        const voice = this.select.value;
        if (!this.models.has(voice) || this.downloaded.has(voice)) return;
        return this.runModel('download', voice, undefined, 'Downloading voice…');
    }

    async remove() {
        const voice = this.select.value;
        if (!this.models.has(voice) || !this.downloaded.has(voice) || this.busy) return;
        this.stopAudio();
        this.stopWorker();
        await this.runModel('remove', voice, undefined, 'Removing saved voice…');
        this.stopWorker();
    }

    stopAudio() {
        this.speech?.cancel();
        if (this.audio) {
            this.audio.pause();
            URL.revokeObjectURL(this.audio.src);
            this.audio = null;
        }
    }

    stopWorker() {
        this.worker?.terminate();
        this.worker = null;
        this.workerVoice = null;
    }

    async runModel(action, voice, text, message) {
        if (this.busy) return;
        if (!this.canDownload()) {
            this.notify('Voice downloads require HTTPS or localhost. You can use a device voice here.', 'error');
            return;
        }

        this.busy = true;
        this.render(message);
        if (action === 'download' || (action === 'play' && !this.downloaded.has(voice))) {
            this.progress.hidden = false;
            this.progress.removeAttribute('value');
        }
        let errorMessage;
        try {
            const result = await this.requestWorker(action, voice, text);
            this.downloaded = new Set(result.downloaded);
            if (result.audio) {
                const url = URL.createObjectURL(result.audio);
                const audio = new Audio(url);
                this.audio = audio;
                audio.addEventListener('ended', () => {
                    if (this.audio === audio) this.stopAudio();
                }, { once: true });
                try {
                    await audio.play();
                    audio.addEventListener('error', () => {
                        if (this.audio !== audio) return;
                        this.stopAudio();
                        this.notify('Could not play the generated audio. Check your audio output and try again.', 'error');
                    }, { once: true });
                } catch (error) {
                    this.stopAudio();
                    errorMessage = error.name === 'NotAllowedError'
                        ? 'The browser blocked audio. Allow audio for this site and try Play sample again.'
                        : 'Could not play the generated audio. Check your audio output and try again.';
                }
            }
        } catch (error) {
            this.stopWorker();
            console.warn('Voice operation failed:', error);
            errorMessage = action === 'list'
                ? 'Could not check saved voices. Try the download again or select a device voice.'
                : 'Voice operation failed. Check the connection and available browser storage, then retry or select a device voice.';
        } finally {
            this.busy = false;
            this.progress.hidden = true;
            this.render(errorMessage);
        }
        if (errorMessage && action !== 'list') this.notify(errorMessage, 'error');
    }

    requestWorker(action, voice, text) {
        if (!this.worker) {
            this.worker = new Worker('assets/js/pronunciation-worker.js?v=3.4', { type: 'module' });
            this.workerVoice = voice;
        }
        const worker = this.worker;
        return new Promise((resolve, reject) => {
            const timeout = setTimeout(() => reject(new Error('Voice request timed out')), 600_000);
            const finish = result => {
                clearTimeout(timeout);
                worker.onmessage = null;
                worker.onerror = null;
                if (result.error) reject(new Error(result.error));
                else resolve(result);
            };
            worker.onerror = event => finish({ error: event.message || 'Voice worker could not start' });
            worker.onmessage = ({ data }) => {
                if (!data.progress) {
                    finish(data);
                    return;
                }
                const { loaded, total } = data.progress;
                if (total > 0) this.progress.value = 100 * loaded / total;
                this.status.textContent = `Downloading voice: ${(loaded / 1_000_000).toFixed(1)} MB of ${total > 0 ? (total / 1_000_000).toFixed(1) : 'about 63.2'} MB…`;
            };
            worker.postMessage({ action, voice, text });
        });
    }
}
