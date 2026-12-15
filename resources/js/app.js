import './bootstrap';
import Alpine from 'alpinejs';
import { gsap } from 'gsap';
import { Chart, BarController, BarElement, CategoryScale, DoughnutController, ArcElement, LinearScale, Tooltip, Legend } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, DoughnutController, ArcElement, LinearScale, Tooltip, Legend);

window.Alpine = Alpine;
window.gsap = gsap;

Alpine.start();

document.addEventListener('DOMContentLoaded', () => {
	gsap.from('[data-reveal]', {
		opacity: 0,
		y: 12,
		duration: 0.55,
		stagger: 0.06,
		ease: 'power2.out',
		clearProps: 'all',
	});

	document.querySelectorAll('[data-chart]').forEach((canvas) => {
		const config = JSON.parse(canvas.dataset.chart);
		new Chart(canvas, config);
	});

	document.querySelectorAll('[data-task-filter]').forEach((button) => {
		button.addEventListener('click', () => {
			const filter = button.dataset.taskFilter;
			document.querySelectorAll('[data-task-filter]').forEach((item) => {
				const active = item === button;
				item.setAttribute('aria-pressed', String(active));
				item.classList.toggle('bg-slate-950', active);
				item.classList.toggle('text-white', active);
				item.classList.toggle('bg-white', !active);
				item.classList.toggle('text-slate-600', !active);
			});
			document.querySelectorAll('[data-task-card]').forEach((card) => {
				card.hidden = filter !== 'all' && card.dataset.taskStatus !== filter;
			});
		});
	});

	document.querySelectorAll('[data-file-preview]').forEach((wrapper) => {
		const input = wrapper.querySelector('[data-file-input]');
		const cameraInput = wrapper.querySelector('[data-camera-input]');
		const cameraOpen = wrapper.querySelector('[data-camera-open]');
		const cameraModal = wrapper.querySelector('[data-camera-modal]');
		const cameraVideo = wrapper.querySelector('[data-camera-video]');
		const cameraCancel = wrapper.querySelector('[data-camera-cancel]');
		const cameraCapture = wrapper.querySelector('[data-camera-capture]');
		let cameraStream = null;
		const selected = wrapper.querySelector('[data-file-selected]');
		const name = wrapper.querySelector('[data-file-name]');
		const image = wrapper.querySelector('[data-file-image]');
		const clear = wrapper.querySelector('[data-file-clear]');
		let previewUrl = null;

		if (!input || !selected || !name || !clear) return;

		const update = () => {
			if (previewUrl) {
				URL.revokeObjectURL(previewUrl);
				previewUrl = null;
			}

			const file = input.files?.[0];
			selected.classList.toggle('hidden', !file);
			selected.classList.toggle('flex', Boolean(file));

			if (!file) {
				if (image) {
					image.removeAttribute('src');
					image.classList.add('hidden');
				}
				name.textContent = '';
				return;
			}

			name.textContent = file.name;
			if (image && file.type.startsWith('image/')) {
				previewUrl = URL.createObjectURL(file);
				image.src = previewUrl;
				image.classList.remove('hidden');
			} else if (image) {
				image.removeAttribute('src');
				image.classList.add('hidden');
			}
		};

		const closeCamera = () => {
			cameraStream?.getTracks().forEach((track) => track.stop());
			cameraStream = null;
			if (cameraVideo) cameraVideo.srcObject = null;
			cameraModal?.classList.add('hidden');
			cameraModal?.classList.remove('flex');
		};

		cameraOpen?.addEventListener('click', async () => {
			if (!navigator.mediaDevices?.getUserMedia || !cameraModal || !cameraVideo) {
				cameraInput?.click();
				return;
			}

			try {
				cameraStream = await navigator.mediaDevices.getUserMedia({
					video: { facingMode: { ideal: 'environment' } },
					audio: false,
				});
				cameraVideo.srcObject = cameraStream;
				cameraModal.classList.remove('hidden');
				cameraModal.classList.add('flex');
				await cameraVideo.play();
			} catch (error) {
				closeCamera();
				cameraInput?.click();
			}
		});

		cameraCancel?.addEventListener('click', closeCamera);
		cameraCapture?.addEventListener('click', () => {
			if (!cameraVideo?.videoWidth || !cameraVideo?.videoHeight) return;

			const maxWidth = 1920;
			const scale = Math.min(1, maxWidth / cameraVideo.videoWidth);
			const canvas = document.createElement('canvas');
			canvas.width = Math.round(cameraVideo.videoWidth * scale);
			canvas.height = Math.round(cameraVideo.videoHeight * scale);
			canvas.getContext('2d')?.drawImage(cameraVideo, 0, 0, canvas.width, canvas.height);
			canvas.toBlob((blob) => {
				if (!blob) return;

				const file = new File([blob], `foto-${Date.now()}.jpg`, { type: 'image/jpeg' });
				const transfer = new DataTransfer();
				transfer.items.add(file);
				input.files = transfer.files;
				closeCamera();
				update();
			}, 'image/jpeg', 0.9);
		});

		input.addEventListener('change', update);
		cameraInput?.addEventListener('change', () => {
			if (!cameraInput.files?.length) return;

			const transfer = new DataTransfer();
			Array.from(cameraInput.files).forEach((file) => transfer.items.add(file));
			input.files = transfer.files;
			update();
		});
		clear.addEventListener('click', () => {
			input.value = '';
			if (cameraInput) cameraInput.value = '';
			update();
		});
	});

	new Set(document.querySelectorAll('form[method="POST" i], form[data-loading-form]')).forEach((form) => {
		form.addEventListener('submit', (event) => {
			if (form.dataset.submitting === 'true') {
				event.preventDefault();
				return;
			}

			form.dataset.submitting = 'true';

			// Tombol submit yang diklik (mis. decision=approve/reject di QC)
			// tidak ikut terkirim kalau langsung di-disable, jadi nilainya
			// disalin dulu ke hidden input sebelum tombol dikunci.
			const submitter = event.submitter;
			if (submitter?.name) {
				const hidden = document.createElement('input');
				hidden.type = 'hidden';
				hidden.name = submitter.name;
				hidden.value = submitter.value;
				form.appendChild(hidden);
			}

			form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach((button) => {
				button.disabled = true;
			});

			const button = form.querySelector('[data-loading-button]');
			if (button) {
				button.textContent = button.dataset.loadingText || 'Menyimpan...';
			}
		});
	});
});
