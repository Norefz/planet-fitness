<script>
  document.querySelectorAll('[data-direct-image-upload-form]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      const fileInput = form.querySelector('input[type="file"]');
      const file = fileInput?.files?.[0];
      if (!file) return;

      event.preventDefault();

      const status = form.querySelector('[data-image-upload-status]');
      const submitButton = event.submitter;
      const originalButtonText = submitButton?.textContent;
      const allowedExtensions = ['jpg', 'jpeg', 'png', 'webp'];
      const extension = file.name.split('.').pop().toLowerCase();
      const showStatus = (message, isError = false) => {
        status.textContent = message;
        status.classList.remove('hidden', 'text-primary-700', 'text-red-600');
        status.classList.add(isError ? 'text-red-600' : 'text-primary-700');
      };

      if (file.size > Number(form.dataset.maxBytes || 2097152)) {
        showStatus('Ukuran foto maksimal 2 MB.', true);
        return;
      }
      if (!allowedExtensions.includes(extension)) {
        showStatus('Format foto harus JPG, PNG, atau WEBP.', true);
        return;
      }

      if (submitButton) {
        submitButton.disabled = true;
        submitButton.textContent = 'Mengunggah foto…';
      }
      showStatus('Mengunggah foto langsung ke Cloudinary…');

      try {
        const csrfToken = form.querySelector('input[name="_token"]')?.value;
        const signatureResponse = await fetch(form.dataset.signatureUrl, {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrfToken,
          },
        });
        const signed = await signatureResponse.json();
        if (!signatureResponse.ok) {
          throw new Error(signed.message || 'Gagal menyiapkan upload Cloudinary.');
        }

        const uploadData = new FormData();
        uploadData.append('file', file);
        uploadData.append('api_key', signed.api_key);
        uploadData.append('timestamp', signed.timestamp);
        uploadData.append('folder', signed.folder);
        uploadData.append('public_id', signed.public_id);
        uploadData.append('signature', signed.signature);

        const uploadResponse = await fetch(signed.upload_url, {
          method: 'POST',
          body: uploadData,
        });
        const uploaded = await uploadResponse.json();
        if (!uploadResponse.ok) {
          throw new Error(uploaded.error?.message || 'Cloudinary gagal menerima foto.');
        }
        if (uploaded.resource_type !== 'image' || !uploaded.public_id || !uploaded.version
            || !uploaded.format || !uploaded.signature || !uploaded.secure_url) {
          throw new Error('Cloudinary mengembalikan data foto yang tidak lengkap.');
        }

        ['public_id', 'version', 'format', 'signature', 'secure_url'].forEach((field) => {
          const input = form.querySelector(`[data-image-upload-field="${field}"]`);
          input.value = uploaded[field];
          input.disabled = false;
        });
        ['timestamp', 'upload_ticket'].forEach((field) => {
          const input = form.querySelector(`[data-image-upload-field="${field}"]`);
          input.value = signed[field];
          input.disabled = false;
        });

        fileInput.value = '';
        showStatus('Upload selesai. Menyimpan profil…');
        form.submit();
      } catch (error) {
        showStatus(error.message || 'Upload gagal. Coba lagi.', true);
        if (submitButton) {
          submitButton.disabled = false;
          submitButton.textContent = originalButtonText;
        }
      }
    });
  });
</script>
