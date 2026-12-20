let library;

async function modelDirectory() {
    const storage = await navigator.storage.getDirectory();
    return storage.getDirectoryHandle('piper', { create: true });
}

async function listDownloads(piper) {
    const directory = await modelDirectory();
    const downloaded = [];
    for (const voice of await piper.stored()) {
        try {
            const model = await directory.getFileHandle(`${voice}.onnx`);
            const config = await directory.getFileHandle(`${voice}.onnx.json`);
            if ((await model.getFile()).size && (await config.getFile()).size) downloaded.push(voice);
        } catch (error) {
            if (error.name !== 'NotFoundError') throw error;
        }
    }
    return downloaded;
}

self.onmessage = async ({ data: { action, voice, text } }) => {
    try {
        library ??= await import('https://esm.sh/@mintplex-labs/piper-tts-web@1.0.3?deps=onnxruntime-web@1.18.0');
        const reportProgress = ({ loaded, total }) => self.postMessage({ progress: { loaded, total } });

        let audio;
        if (action === 'play' || action === 'download') {
            // Initializing the voice also saves the model and configuration to browser storage.
            // It verifies the model is usable before the app marks the download as ready.
            const session = await library.TtsSession.create({ voiceId: voice, progress: reportProgress });
            if (action === 'play') audio = await session.predict(text);
        } else if (action === 'remove') {
            const directory = await modelDirectory();
            for (const extension of ['onnx', 'onnx.json']) {
                try {
                    await directory.removeEntry(`${voice}.${extension}`);
                } catch (error) {
                    if (error.name !== 'NotFoundError') throw error;
                }
            }
        }

        const downloaded = await listDownloads(library);
        if (action === 'download' && !downloaded.includes(voice)) {
            throw new Error('The browser could not save the downloaded voice.');
        }
        self.postMessage({ audio, downloaded });
    } catch (error) {
        self.postMessage({ error: error.message || 'Voice engine failed' });
    }
};
