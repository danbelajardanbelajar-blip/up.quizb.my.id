const createClassroomReportPdf = (() => {
  const cdn = 'https://cdn.jsdelivr.net/npm/pdfmake@0.3.15/build/';
  let library;

  function loadScript(file, integrity) {
    return new Promise((resolve, reject) => {
      const script = document.createElement('script');
      script.src = cdn + file;
      script.integrity = `sha384-${integrity}`;
      script.crossOrigin = 'anonymous';
      script.onload = () => resolve();
      script.onerror = () => {
        script.remove();
        reject(new Error('Komponen PDF gagal dimuat. Silakan coba lagi.'));
      };
      document.head.appendChild(script);
    });
  }

  function loadPdfMake() {
    if (!library) {
      library = (async () => {
        if (!window.pdfMake) {
          await loadScript('pdfmake.min.js', 'lJjkNYQHjhYWjPQ1J+VRmUWLHQmI3rSWm4a1O5DgTZE9pnOWGEIZrB1+6CPiCBO4');
        }
        await loadScript('vfs_fonts.js', '9S7Ilxk6Bury0z1E97Cu5/6L5cbtrw+G107/510IFVp+yr3HL03mhYwvDqMVryit');
        return window.pdfMake;
      })().catch(error => {
        library = undefined;
        throw error;
      });
    }
    return library;
  }

  function reportTable(title, labels, widths, rows) {
    const spanningRow = (text, style) => [
      { text, style, colSpan: labels.length },
      ...Array(labels.length - 1).fill(''),
    ];
    return {
      layout: 'lightHorizontalLines',
      margin: [0, 0, 0, 16],
      table: {
        headerRows: 2,
        keepWithHeaderRows: 1,
        widths,
        body: [
          spanningRow(title, 'section'),
          labels.map(text => ({ text, style: 'column' })),
          ...(rows.length ? rows : [spanningRow('Belum ada siswa di kelas ini', 'muted')]),
        ],
      },
    };
  }

  function documentDefinition(report, now) {
    const { class: classroom, assignments, members, scores } = report;
    const dateTime = value => value ? new Date(value).toLocaleString('id-ID') : '-';
    const title = `Rekap Nilai Kelas: ${classroom.name}`;
    const content = [
      { text: title, style: 'title' },
      { text: `Diekspor: ${dateTime(now)}`, style: 'muted', margin: [0, 0, 0, 12] },
    ];
    const scoreFor = (member, assignment) => scores[member.id]?.[assignment.id];
    const summaries = members.map(member => {
      const submissions = assignments.map(assignment => scoreFor(member, assignment));
      const submitted = submissions.filter(score => score?.submitted_at);
      const grades = submitted.map(score => score.score).filter(score => score != null);
      return {
        grades: submissions.map(score => score?.submitted_at ? score.score ?? '-' : '-'),
        average: grades.length ? Math.round(grades.reduce((sum, score) => sum + score, 0) / grades.length) : '-',
        total: `${submitted.length} / ${assignments.length}`,
      };
    });

    // Keep the student columns and overall totals visible in each group of tasks.
    const tasksPerTable = 5;
    for (let start = 0; start < assignments.length; start += tasksPerTable) {
      const group = assignments.slice(start, start + tasksPerTable);
      const section = assignments.length > tasksPerTable
        ? `Rekap Nilai | Tugas ${start + 1}-${start + group.length} dari ${assignments.length}`
        : 'Rekap Nilai';
      content.push(reportTable(
        section,
        ['No', 'Nama Siswa', 'Email', ...group.map(assignment => assignment.title), 'Rata-rata', 'Tugas Selesai'],
        [22, 107, 143, ...group.map(() => '*'), 47, 51],
        members.map((member, index) => {
          const { grades, average, total } = summaries[index];
          return [index + 1, member.name, member.email, ...grades.slice(start, start + group.length), average, total];
        }),
      ));
    }

    const modes = { bebas: 'Bebas', instant: 'Instan', end: 'Akhir', exam: 'Ujian' };
    for (const [index, assignment] of assignments.entries()) {
      const rows = members.map((member, memberIndex) => {
        const score = scoreFor(member, assignment);
        const submitted = Boolean(score?.submitted_at);
        const duration = submitted ? score.time_taken : null;
        return [
          memberIndex + 1, member.name, member.email,
          submitted ? score.score ?? '-' : '-',
          submitted ? score.correct_count ?? '-' : '-',
          duration == null ? '-' : `${Math.floor(duration / 60)}m ${duration % 60}s`,
          dateTime(score?.submitted_at),
          submitted ? 'Sudah Kumpul' : 'Belum Kumpul',
        ];
      });
      const mode = modes[assignment.mode] ?? assignment.mode ?? '-';
      const details = `Mode: ${mode} | Batas waktu: ${dateTime(assignment.deadline)}`;
      content.push(reportTable(
        `Detail Tugas ${index + 1}: ${assignment.title}\n${details}`,
        ['No', 'Nama Siswa', 'Email', 'Skor', 'Jawaban Benar', 'Durasi', 'Waktu Kumpul', 'Status'],
        [22, '*', '*', 39, 58, 60, 99, 79],
        rows,
      ));
    }

    return {
      info: { title },
      pageSize: 'A4',
      pageOrientation: 'landscape',
      pageMargins: [30, 30, 30, 35],
      defaultStyle: { fontSize: 9, color: '#1f2937' },
      styles: {
        title: { fontSize: 20, bold: true, margin: [0, 0, 0, 4] },
        section: { fontSize: 11, bold: true, margin: [0, 3, 0, 3], fillColor: '#e2e8f0' },
        column: { bold: true, fillColor: '#f1f5f9' },
        muted: { color: '#475569' },
      },
      footer: (page, total) => ({
        text: `${page} / ${total}`, alignment: 'right', margin: [30, 5, 30, 0], style: 'muted',
      }),
      content,
    };
  }

  return async report => {
    const pdfMake = await loadPdfMake();
    const now = new Date();
    const date = now.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: 'numeric' }).replace(/\//g, '-');
    const name = report.class.name.trim().replace(/[^\p{L}\p{N}-]+/gu, '_').slice(0, 80) || report.class.id;
    const blob = await pdfMake.createPdf(documentDefinition(report, now)).getBlob();
    return { blob, filename: `Nilai_Kelas_${name}_${date}.pdf` };
  };
})();
